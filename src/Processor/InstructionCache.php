<?php

declare(strict_types=1);

namespace ABadCafe\G8PHPhousand\Processor;

use ABadCafe\G8PHPhousand\Device\IBusAccessible;
use Closure;
use DomainException;
use InvalidArgumentException;

/** Cache translations for explicitly configured ranges of repeatable instruction reads. */
final class InstructionCache
{
    private const SLOT_MASK = 255;
    private const PAGE_MASK = 255;

    /** @var array<int, array{end:int,immutable:bool}> */
    private array $aRanges = [];

    /** @var array<int, array{pc:int,end:int,last:int,immutable:bool,words:array<int,int>,code:Closure|int|false}> */
    private array $aEntries = [];
    public private(set) int $iEpoch = 0;

    /**
     * Ranges use the addresses seen by the CPU, and reads must have no observable effects.
     * Mark a range immutable only if its words stay fixed until the cache is cleared.
     *
     * @param list<array{0:int,1:int,2?:bool}> $aRanges Start address, byte length and optional immutability.
     */
    public function __construct(array $aRanges)
    {
        foreach ($aRanges as $aRange) {
            [$iStart, $iLength] = $aRange;
            if ($iStart < 0 || $iStart > ISize::MASK_LONG || $iLength < ISize::WORD ||
                $iLength > ISize::MASK_LONG - $iStart + 1 || (($iStart | $iLength) & 1) ||
                isset($this->aRanges[$iStart])
            ) {
                throw new InvalidArgumentException('Invalid instruction cache range');
            }
            $this->aRanges[$iStart] = [
                'end' => $iStart + $iLength,
                'immutable' => $aRange[2] ?? false,
            ];
        }
        ksort($this->aRanges, SORT_NUMERIC);
        $iPreviousEnd = 0;
        foreach ($this->aRanges as $iStart => $aRange) {
            if ($iStart < $iPreviousEnd) {
                throw new InvalidArgumentException('Overlapping instruction cache ranges');
            }
            $iPreviousEnd = $aRange['end'];
        }
    }

    public function __clone()
    {
        // The configuration can be shared. The compiled closures belong to one CPU.
        $this->clear();
    }

    public function clear(?int $iLine = null): void
    {
        ++$this->iEpoch;
        if (null === $iLine) {
            $this->aEntries = [];
            return;
        }
        foreach ($this->aEntries as $iSlot => $aEntry) {
            if (($aEntry['pc'] & self::PAGE_MASK) <= $iLine + 3 &&
                ($aEntry['last'] & self::PAGE_MASK) >= $iLine
            ) {
                unset($this->aEntries[$iSlot]);
            }
        }
    }

    public function matchesInstruction(IBusAccessible $oBus, int $iPC, int $iOpcode, ?int $iExtension = null): bool
    {
        try {
            return $oBus->readWord($iPC) === $iOpcode &&
                (null === $iExtension || $oBus->readWord($iPC + ISize::WORD) === $iExtension);
        } catch (Fault\Access | Fault\Address | DomainException) {
            // The interpreter takes the fault if execution reaches this word.
            return false;
        }
    }

    /** Return a translation, a fetched opcode for the interpreter, or null for a cold miss. */
    public function getTranslation(IBusAccessible $oBus, int $iPC, bool $bFrozen, Closure $cCompile): Closure|int|null
    {
        if (($iPC & 1) || $iPC < 0 || $iPC > ISize::MASK_LONG) {
            return null;
        }
        $iSlot = ($iPC >> 1) & self::SLOT_MASK;
        $aEntry = $this->aEntries[$iSlot] ?? null;
        if (null === $aEntry || $aEntry['pc'] !== $iPC) {
            if (!$bFrozen) {
                $this->recordVisit($iPC, $iSlot);
            }
            return null;
        }

        $mCode = $aEntry['code'];
        if (false === $mCode) {
            if ($bFrozen) {
                return null;
            }
            return $this->compile($oBus, $iSlot, $aEntry, $cCompile);
        }
        if (is_int($mCode)) {
            if ($aEntry['immutable']) {
                return $mCode;
            }
            $iOpcode = $this->readAvailableWord($oBus, $iPC);
            if ($iOpcode !== $mCode) {
                $this->aEntries[$iSlot]['code'] = false;
            }
            return $iOpcode;
        }

        $iOpcode = null;
        if ($aEntry['words'] && !$this->matches($oBus, $aEntry['words'], $iOpcode)) {
            $this->aEntries[$iSlot]['code'] = false;
            $this->aEntries[$iSlot]['last'] = $iPC + 1;
            $this->aEntries[$iSlot]['words'] = [];
            return $iOpcode;
        }
        return $mCode;
    }

    private function recordVisit(int $iPC, int $iSlot): void
    {
        foreach ($this->aRanges as $iStart => $aRange) {
            if ($iPC < $iStart) {
                return;
            }
            if ($iPC < $aRange['end']) {
                $this->aEntries[$iSlot] = [
                    'pc' => $iPC,
                    'end' => min(($iPC | self::PAGE_MASK) + 1, $aRange['end']),
                    'last' => $iPC + 1,
                    'immutable' => $aRange['immutable'],
                    'words' => [],
                    'code' => false,
                ];
                return;
            }
        }
    }

    private function compile(IBusAccessible $oBus, int $iSlot, array $aEntry, Closure $cCompile): Closure|int|null
    {
        $aWords = [];
        $bFetchFault = false;
        $iStart = $aEntry['pc'];
        $iEnd = $aEntry['end'];
        $cReadWord = function (int $iAddress) use ($oBus, $iStart, $iEnd, &$aWords, &$bFetchFault): ?int {
            if (($iAddress & 1) || $iAddress < $iStart || $iAddress >= $iEnd) {
                return null;
            }
            $iWord = $this->readAvailableWord($oBus, $iAddress);
            if (null === $iWord) {
                $bFetchFault = true;
                return null;
            }
            return $aWords[$iAddress] = $iWord;
        };
        $aSpan = $cCompile($cReadWord, $iStart, $iEnd, $aEntry['immutable']);
        if (null === $aSpan) {
            $iOpcode = $aWords[$iStart] ?? null;
            if (!$bFetchFault && null !== $iOpcode) {
                $this->aEntries[$iSlot]['code'] = $iOpcode;
            }
            return $iOpcode;
        }

        [$aEntry['code'], $aEntry['last']] = $aSpan;
        if (!$aEntry['immutable']) {
            // Compilation can read one more opcode to decide where the span ends.
            foreach ($aWords as $iAddress => $iWord) {
                if ($iAddress > $aEntry['last']) {
                    unset($aWords[$iAddress]);
                }
            }
            $aEntry['words'] = $aWords;
        }
        $this->aEntries[$iSlot] = $aEntry;
        return $aEntry['code'];
    }

    private function readAvailableWord(IBusAccessible $oBus, int $iAddress): ?int
    {
        try {
            return $oBus->readWord($iAddress);
        } catch (Fault\Access | Fault\Address | DomainException) {
            // The interpreter takes the fault if execution reaches this word.
            return null;
        }
    }

    private function matches(IBusAccessible $oBus, array $aWords, ?int &$iOpcode): bool
    {
        try {
            foreach ($aWords as $iAddress => $iWord) {
                $iRead = $oBus->readWord($iAddress);
                $iOpcode ??= $iRead;
                if ($iRead !== $iWord) {
                    return false;
                }
            }
        } catch (Fault\Access | Fault\Address | DomainException) {
            return false;
        }
        return true;
    }
}
