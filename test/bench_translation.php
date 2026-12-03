<?php

declare(strict_types=1);

namespace ABadCafe\G8PHPhousand\Test;

use ABadCafe\G8PHPhousand\Device;
use ABadCafe\G8PHPhousand\Processor\InstructionCache;
use ABadCafe\G8PHPhousand\Processor\IRegister;
use ABadCafe\G8PHPhousand\Processor\ISize;
use ABadCafe\G8PHPhousand\Processor\PH680P0;
use RuntimeException;

require __DIR__ . '/../src/bootstrap.php';

class TranslationBenchmarkCPU extends PH680P0
{
    public array $aCompileTimes = [];

    protected function compileTranslation(mixed $mSource, int $iEntry, mixed ...$aOptions): ?array
    {
        $iStart = hrtime(true);
        $aSpan = parent::compileTranslation($mSource, $iEntry, ...$aOptions);
        if (null !== $aSpan) {
            $this->aCompileTimes[] = hrtime(true) - $iStart;
        }
        return $aSpan;
    }

    public function executeInterpreter(int $iBudget): int
    {
        for ($iCount = 0; $iCount < $iBudget; ++$iCount) {
            $iOpcode = $this->oOutside->readWord($this->iProgramCounter);
            $this->iProgramCounter += ISize::WORD;
            $this->aExactHandler[$iOpcode]($iOpcode);
        }
        return $iCount;
    }

    public function executeInstructionCache(int $iBudget): int
    {
        // The per-run opcode word cache from bench_rom.php.
        $aInstCache = [];
        for ($iCount = 0; $iCount < $iBudget; ++$iCount) {
            $iOpcode = $aInstCache[$this->iProgramCounter] ?? (
                $aInstCache[$this->iProgramCounter] = $this->oOutside->readWord($this->iProgramCounter)
            );
            $this->iProgramCounter += ISize::WORD;
            $this->aExactHandler[$iOpcode]($iOpcode);
        }
        return $iCount;
    }
}

function prepare(TranslationBenchmarkCPU $oCPU, Device\Memory\BinaryRAM $oRAM): void
{
    $oRAM->writeLong(0x100, 0);
    $oRAM->writeWord(0x104, 0);
    $oRAM->writeByte(0x108, 0);
    $oCPU->setPC(0);
    $oCPU->setRegister('d0', 0)->setRegister('d1', 0xFFFF)->setRegister('d2', 0)->setRegister('d3', 0);
    $oCPU->setRegister('a0', 0x100)->setRegister('a1', 0x104)->setRegister('a2', 0x108)->setRegister('ccr', 0);
}

function median(array $aSamples): float
{
    sort($aSamples, SORT_NUMERIC);
    return $aSamples[intdiv(count($aSamples), 2)];
}

$aOPcache = function_exists('opcache_get_status') ? opcache_get_status() : false;
printf("PHP %s, OPcache JIT %s\n", PHP_VERSION, empty($aOPcache['jit']['on']) ? 'off' : 'on');

foreach ([
    'Independent registers' => [[0x5280, 0x5342, 0x5203], 65536, false, true],
    'Dependent register'     => [[0x5280, 0x5340, 0x5200], 0, false, true],
    'Bus'                    => [[0x5290, 0x5212, 0x5312], 65536, true, true],
    'Bus with writable code' => [[0x5290, 0x5212, 0x5312], 65536, true, false],
] as $sWorkload => [$aOperations, $iExpected, $bUsesDataRAM, $bImmutable]) {
    $aWords = [...$aOperations, 0x51C9, 0xFFF8, 0x4E72, 0];
    $iCodeSize = count($aWords) * ISize::WORD;
    if ($bImmutable) {
        $oCode = new Device\Memory\CodeROM(pack('n*', ...$aWords));
    } else {
        $oCode = new Device\Memory\BinaryRAM(16);
        foreach ($aWords as $iIndex => $iWord) {
            $oCode->writeWord($iIndex * ISize::WORD, $iWord);
        }
    }
    $oRAM = new Device\Memory\BinaryRAM(256, 0x100);
    $oMap = new Device\PagedMap(8);
    $oMap->add($oCode);
    $oMap->add($oRAM);
    $oBaseline = new TranslationBenchmarkCPU($oMap, true);
    $oCPU = new TranslationBenchmarkCPU($oMap);
    // The same harness also runs against the original JIT.
    if (method_exists($oCPU, 'setInstructionCache')) {
        $oCPU->setInstructionCache(new InstructionCache([[0, $iCodeSize, $bImmutable]]));
    }
    $iCount = 4 * 65536;

    for ($i = 0; $i < 11; ++$i) {
        $oCPU->setRegister('cacr', IRegister::CACR_ENABLE | IRegister::CACR_CLEAR_ALL);
        for ($j = 0; $j < 2; ++$j) {
            prepare($oCPU, $oRAM);
            $oCPU->executeFor($bImmutable ? 1 : 4);
        }
    }
    if (11 !== count($oCPU->aCompileTimes)) {
        throw new RuntimeException('Expected one compilation for each cold run');
    }
    printf("\n%s, %d instructions per run, compile median %.1f us\n", $sWorkload, $iCount, median($oCPU->aCompileTimes) / 1000);

    $aMethods = [
        'Interpreter loop' => [$oBaseline, 'executeInterpreter'],
        'Instruction cache' => [$oBaseline, 'executeInstructionCache'],
        'PH680P0 interpreter' => [$oCPU, 'executeFor'],
        '68k-to-PHP JIT' => [$oCPU, 'executeFor'],
    ];
    $aTimings = [];
    for ($i = 0; $i < 13; ++$i) {
        foreach ($aMethods as $sMode => [$oRunner, $sMethod]) {
            $oRunner->setRegister('cacr', '68k-to-PHP JIT' === $sMode ? IRegister::CACR_ENABLE : 0);
            prepare($oRunner, $oRAM);
            $iStart = hrtime(true);
            $iRetired = $oRunner->$sMethod($iCount);
            $iElapsed = hrtime(true) - $iStart;

            $iAccumulated = $bUsesDataRAM ? $oRAM->readLong(0x100) : $oRunner->getRegister('d0');
            $iWord = $bUsesDataRAM ? $oRAM->readWord(0x104) : $oRunner->getRegister('d2');
            $iByte = $bUsesDataRAM ? $oRAM->readByte(0x108) : $oRunner->getRegister('d3');
            $iCCR = $bUsesDataRAM ? IRegister::CCR_ZERO : (IRegister::CCR_MASK_XC | IRegister::CCR_ZERO);
            if ($iCount !== $iRetired || 10 !== $oRunner->getPC() || 0xFFFF !== $oRunner->getRegister('d1') ||
                $iExpected !== $iAccumulated || 0 !== $iWord || 0 !== $iByte ||
                $iCCR !== $oRunner->getRegister('ccr')
            ) {
                throw new RuntimeException('Unexpected final state for ' . $sWorkload . ' / ' . $sMode);
            }
            if ($i >= 4) {
                $aTimings[$sMode][] = $iElapsed;
            }
        }
    }
    if (11 !== count($oCPU->aCompileTimes)) {
        throw new RuntimeException('Unexpected compilation during steady-state measurement');
    }
    foreach ($aTimings as $sMode => $aSamples) {
        $fNanoseconds = median($aSamples);
        printf("%-20s %7.2f ms  %6.2f MIPS\n", $sMode, $fNanoseconds / 1e6, $iCount * 1000 / $fNanoseconds);
    }
    unset($aMethods, $oRunner, $oBaseline, $oCPU);
    gc_collect_cycles();
}
