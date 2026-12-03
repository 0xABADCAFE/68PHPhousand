<?php

declare(strict_types=1);

namespace ABadCafe\G8PHPhousand\Test;

use ABadCafe\G8PHPhousand\Device;
use ABadCafe\G8PHPhousand\Processor\Fault;
use ABadCafe\G8PHPhousand\Processor\InstructionCache;
use ABadCafe\G8PHPhousand\Processor\IRegister;
use ABadCafe\G8PHPhousand\Processor\ISize;
use ABadCafe\G8PHPhousand\Processor\IVector;
use ABadCafe\G8PHPhousand\Processor\PH680P0;

require __DIR__ . '/bootstrap.php';

class TranslationCPU extends PH680P0
{
    public function __construct(Device\IBusAccessible $oBus)
    {
        // Each CPU has tens of thousands of opcode handlers, some of which refer back to the CPU.
        gc_collect_cycles();
        parent::__construct($oBus);
    }

    public function hasTranslation(int $iPC): bool
    {
        foreach ($this->translationEntries() as $aEntry) {
            if ($aEntry['pc'] === $iPC && $aEntry['code'] instanceof \Closure) {
                return true;
            }
        }
        return false;
    }

    public function translationSlotsUsed(): int
    {
        return count($this->translationEntries());
    }

    public function withCode(int $iStart, int $iLength, bool $bImmutable = false): self
    {
        return $this->setInstructionCache(new InstructionCache([[$iStart, $iLength, $bImmutable]]));
    }

    private function translationEntries(): array
    {
        static $oEntries;
        $oEntries ??= new \ReflectionProperty(InstructionCache::class, 'aEntries');
        return null === $this->oInstructionCache ? [] : $oEntries->getValue($this->oInstructionCache);
    }
}

class InspectingTranslationCPU extends TranslationCPU
{
    public string $sLastTranslation = '';

    protected function evaluateTemplateCode(string $sCode): \Closure
    {
        if (str_starts_with($sCode, 'return function (int &$iRetired,')) {
            $this->sLastTranslation = $sCode;
        }
        return parent::evaluateTemplateCode($sCode);
    }
}

function wordsToRAM(array $aWords, int $iLength = 256): Device\Memory\BinaryRAM
{
    $oRAM = new Device\Memory\BinaryRAM($iLength);
    foreach ($aWords as $iIndex => $iWord) {
        $oRAM->writeWord($iIndex * 2, $iWord);
    }
    return $oRAM;
}

function makeInterpreter(Device\IBusAccessible $oBus): TranslationCPU
{
    $oCPU = new TranslationCPU($oBus);
    $oCPU->setRegister('cacr', 0);
    return $oCPU;
}

function runSpan(PH680P0 $oCPU, int $iPC, array $aInputs, int $iBudget): array
{
    $oCPU->setPC($iPC);
    foreach ($aInputs as $sRegister => $iValue) {
        $oCPU->setRegister($sRegister, $iValue);
    }
    $iCount = $oCPU->executeFor($iBudget);
    $aState = [$iCount, $oCPU->getPC()];
    foreach (array_merge(IRegister::DATA_NAMES, IRegister::ADDR_NAMES, ['ccr', 'sr', 'ssp', 'usp']) as $sRegister) {
        $aState[] = $oCPU->getRegister($sRegister);
    }
    return $aState;
}

function assertState(array $aExpected, array $aActual, string $sCase): void
{
    assertSame(json_encode($aExpected), json_encode($aActual), $sCase);
}

$oCPU = new TranslationCPU(new Device\Memory\CodeROM(pack('n', 0x60FE)));
$oCPU->executeFor(4);
assertSame(0, $oCPU->translationSlotsUsed(), 'An ordinary bus uses interpreter fetches without a cache delegate');
assertThrown('Cache ranges must not overlap', fn() => new InstructionCache([[0, 4], [2, 2]]), \InvalidArgumentException::class);
assertThrown('Cache ranges must contain whole words', fn() => new InstructionCache([[0, 3]]), \InvalidArgumentException::class);

$oCPU = new TranslationCPU(wordsToRAM([0x4E72, 0x2004]));
assertSame(1, $oCPU->executeFor(1), 'STOP retires after applying its immediate');
assertSame(IRegister::SR_MASK_SUPER, $oCPU->getRegister('sr'), 'STOP updates SR');
assertSame(IRegister::CCR_ZERO, $oCPU->getRegister('ccr'), 'STOP updates CCR');

$oMap = new Device\PagedMap(8);
$oRAM = new Device\Memory\BinaryRAM(256);
$oMap->map($oRAM, 0, 0xFF);
$oMap->add(new Device\Memory\CodeROM(pack('n*', 0x80C1, 0x5250), 0x100)); // DIVU D1,D0; ADDQ.W #1,(A0).
$oMap->add(new Device\Memory\CodeROM(pack('n', 0x4E72), 0x2FE)); // STOP with an unmapped immediate.
$oCPU = new TranslationCPU($oMap);
$aFaultInputs = ['a0' => 0x400, 'a7' => 0xF0, 'd1' => 0, 'sr' => IRegister::SR_MASK_SUPER];
foreach ([
    'fetch' => [0x400, IVector::VOFS_ACCESS_FAULT, 14],
    'operand' => [0x102, IVector::VOFS_ACCESS_FAULT, 14],
    'STOP immediate' => [0x2FE, IVector::VOFS_ACCESS_FAULT, 14],
    'divide by zero' => [0x100, IVector::VOFS_INTEGER_DIVIDE_BY_ZERO, 6],
] as $sFault => [$iPC, $iVector, $iFrameSize]) {
    $oRAM->writeLong($iVector, $iPC);
    foreach ([0, 1, 2] as $iBudget) {
        $aState = runSpan($oCPU, $iPC, $aFaultInputs, $iBudget);
        assertSame(0, $aState[0], 'A ' . $sFault . ' fault consumes an attempt without retiring');
        assertSame($iPC, $aState[1], 'A ' . $sFault . ' fault returns to its vector');
        assertSame(0xF0 - $iFrameSize * $iBudget, $oCPU->getRegister('a7'), 'The budget bounds ' . $sFault . ' frames');
    }
}

unset($oCPU);

// ADDQ.B #1,D0; SUBQ.W #1,D1; BNE.S loop; STOP #0.
$aWords = [0x5200, 0x5341, 0x66FA, 0x4E72, 0];
$oInterpreter = makeInterpreter(wordsToRAM($aWords));
$oJIT = (new TranslationCPU(wordsToRAM($aWords)))->withCode(0, 256);
assertSame(IRegister::CACR_ENABLE, $oJIT->getRegister('cacr'), 'New processors enable translation by default');
$aInputs = ['d0' => 0xAABBCC7E, 'd1' => 0x12340003, 'ccr' => IRegister::CCR_MASK];
foreach ([32, 32, 1, 2, 3, 4, 8, 9] as $iBudget) {
    assertState(
        runSpan($oInterpreter, 0, $aInputs, $iBudget),
        runSpan($oJIT, 0, $aInputs, $iBudget),
        'Register loop at budget ' . $iBudget
    );
}
assertSame(true, $oJIT->hasTranslation(0), 'Register loop has compiled');

// ADDQ.L #1,D0; DBF D1,loop; STOP #0.
$aWords = [0x5280, 0x51C9, 0xFFFC, 0x4E72, 0];
$oInterpreter = makeInterpreter(wordsToRAM($aWords));
$oJIT = (new TranslationCPU(wordsToRAM($aWords)))->withCode(0, 256);
$oJIT->setRegister('cacr', 1);
$aInputs = ['d0' => 0xFFFFFFFE, 'd1' => 0x12340200, 'ccr' => IRegister::CCR_MASK];
foreach ([1026, 1026, 257, 256, 511] as $iBudget) {
    assertState(
        runSpan($oInterpreter, 0, $aInputs, $iBudget),
        runSpan($oJIT, 0, $aInputs, $iBudget),
        'DBF loop at budget ' . $iBudget
    );
}
assertSame(true, $oJIT->hasTranslation(0), 'DBF loop has compiled');

// Test independent registers, mixed sizes on one register, and a loop that writes its own counter.
$oRAM = wordsToRAM([]);
$oInterpreter = makeInterpreter($oRAM);
$oJIT = (new InspectingTranslationCPU($oRAM))->withCode(0, 256);
foreach ([
    'independent' => [0x5280, 0x5342, 0x5203],
    'dependent' => [0x5280, 0x5340, 0x5200],
    'counter write' => [0x5280, 0x5342, 0x5201],
] as $sLoop => $aBody) {
    foreach ([...$aBody, 0x51C9, 0xFFF8, 0x4E71, 0x4E72, 0] as $iIndex => $iWord) {
        $oRAM->writeWord($iIndex * 2, $iWord);
    }
    runSpan($oJIT, 0, [], 1);
    runSpan($oJIT, 0, [], 1);
    assertSame(true, $oJIT->hasTranslation(0), 'The ' . $sLoop . ' loop has compiled');
    assertSame('counter write' !== $sLoop, str_contains($oJIT->sLastTranslation, 'intdiv('), 'Whole-iteration budget for ' . $sLoop);
    assertSame('independent' === $sLoop, str_contains($oJIT->sLastTranslation, '* ($iIterations - 1)'), 'Combined arithmetic for ' . $sLoop);

    foreach ([0, 1, 63, 64, 0xFFFF] as $iCounter) {
        foreach ([0, 1, 3, 4, 5, 253, 256, 257, 262] as $iBudget) {
            foreach ([0x7F, 0xFF] as $iByte) {
                $aInputs = [
                    'd0' => 0xFFFF0000 | $iByte,
                    'd1' => 0xCAFE0000 | $iCounter,
                    'd2' => 0xAABB8000,
                    'd3' => 0x12345600 | $iByte,
                    'ccr' => IRegister::CCR_MASK,
                ];
                assertState(
                    runSpan($oInterpreter, 0, $aInputs, $iBudget),
                    runSpan($oJIT, 0, $aInputs, $iBudget),
                    sprintf('%s DBF with counter %u and budget %u', $sLoop, $iCounter, $iBudget)
                );
            }
        }
    }
}

$iLoopPC = 0xFFFFFFFA;
$oROM = new Device\Memory\CodeROM(pack('n*', 0x5200, 0x51C9, 0xFFFC), $iLoopPC);
$oJIT->replaceOutside($oROM);
$oJIT->withCode($iLoopPC, $oROM->getLength(), true);
runSpan($oJIT, $iLoopPC, [], 1);
assertSame(0, runSpan($oJIT, $iLoopPC, ['d1' => 0], 2)[1], 'A counted DBF wraps its fall-through PC');

// ADDQ.L #1,D0; DBF D1,loop; MOVEQ #0,D1; BRA.S loop.
$oROM = new Device\Memory\CodeROM(pack('n*', 0x5280, 0x51C9, 0xFFFC, 0x7200, 0x60F6));
$oInterpreter->replaceOutside($oROM);
$oJIT->replaceOutside($oROM);
$oJIT->withCode(0, $oROM->getLength(), true);
runSpan($oJIT, 0, [], 1);
runSpan($oJIT, 0, [], 1);
assertSame(true, $oJIT->hasTranslation(0), 'The short counted loop has compiled');
assertSame(true, str_contains($oJIT->sLastTranslation, 'intdiv('), 'The short loop uses the counted path');
$aInputs = ['d0' => 0xFFFFFFFF, 'd1' => 0, 'ccr' => IRegister::CCR_MASK];
assertState(
    runSpan($oInterpreter, 0, $aInputs, 256),
    runSpan($oJIT, 0, $aInputs, 256),
    'The compiled loop resets its counter at the fall-through'
);
assertSame(1, $oJIT->translationSlotsUsed(), 'The fall-through stays in the entry span for the whole quantum');
foreach ([0, 2, 300] as $iCounter) {
    $aInputs['d1'] = $iCounter;
    foreach ([1, 2, 3, 4, 5, 255, 257, 513] as $iBudget) {
        assertState(
            runSpan($oInterpreter, 0, $aInputs, $iBudget),
            runSpan($oJIT, 0, $aInputs, $iBudget),
            sprintf('Short DBF with counter %u and budget %u', $iCounter, $iBudget)
        );
    }
}

// Reusing the configuration does not share translations between CPUs or buses.
$oCache = new InstructionCache([[0, 2, true]]);
$oInterpreter->replaceOutside(new Device\Memory\CodeROM(pack('n', 0x7001)));
$oInterpreter->setRegister('cacr', 1)->setInstructionCache($oCache);
$oJIT->replaceOutside(new Device\Memory\CodeROM(pack('n', 0x7002)));
$oJIT->setInstructionCache($oCache);
foreach ([$oInterpreter, $oJIT] as $iIndex => $oCPU) {
    runSpan($oCPU, 0, [], 1);
    assertSame($iIndex + 1, runSpan($oCPU, 0, ['d0' => 0], 1)[2], 'Each CPU compiles from its own bus');
    assertSame(true, $oCPU->hasTranslation(0), 'Each CPU gets its own compiled closure');
}
assertSame(1, runSpan($oInterpreter, 0, ['d0' => 0], 1)[2], 'The other CPU leaves the first translation intact');
unset($oCPU);

// BRA.S to a different span; MOVEQ #127,D0 clears the original NZVC flags.
$aWords = [0x6004, 0x4E72, 0, 0x707F, 0x4E72, 0];
$oInterpreter = makeInterpreter(wordsToRAM($aWords));
$oJIT = (new TranslationCPU(wordsToRAM($aWords)))->withCode(0, 256);
$oJIT->setRegister('cacr', 1);
$aInputs = ['d0' => 0xFFFFFFFF, 'ccr' => IRegister::CCR_MASK];
foreach ([8, 8, 1, 2] as $iBudget) {
    assertState(
        runSpan($oInterpreter, 0, $aInputs, $iBudget),
        runSpan($oJIT, 0, $aInputs, $iBudget),
        'Branch out of span at budget ' . $iBudget
    );
}
assertSame(true, $oJIT->hasTranslation(0), 'Branch out of span has compiled');

// Two entries share a later MOVEQ. A byte write changes the instruction in both spans.
$aWords = [0x7000, 0x7201, 0x7402, 0x4E72, 0];
$oRAM = wordsToRAM($aWords);
$oJITRAM = wordsToRAM($aWords);
$oInterpreter = makeInterpreter($oRAM);
$oJIT = (new TranslationCPU($oJITRAM))->withCode(0, $oJITRAM->getLength());
$oJIT->setRegister('cacr', 1);
foreach ([0, 2, 0, 2] as $iPC) {
    runSpan($oJIT, $iPC, [], 3);
}
assertSame(true, $oJIT->hasTranslation(0), 'First overlapping span has compiled');
assertSame(true, $oJIT->hasTranslation(2), 'Second overlapping span has compiled');
$oJITRAM->writeByte(5, 0xFE);
$oRAM->writeByte(5, 0xFE);
foreach ([0, 2, 0, 2] as $iPC) {
    $aInputs = ['d0' => 17, 'd1' => 23, 'd2' => 4, 'ccr' => IRegister::CCR_MASK];
    assertState(
        runSpan($oInterpreter, $iPC, $aInputs, 3),
        runSpan($oJIT, $iPC, $aInputs, 3),
        'Write to a later opcode in overlapping span at ' . $iPC
    );
}

// A translated store in writable code modifies the next instruction.
$aWords = [0x5210, 0x7201, 0x4E72, 0];
$oInterpreter = makeInterpreter(wordsToRAM($aWords, 512));
$oJIT = (new TranslationCPU(wordsToRAM($aWords, 512)))->withCode(0, 512);
$oJIT->setRegister('cacr', 1);
runSpan($oJIT, 0, ['a0' => 0x151], 2);
runSpan($oJIT, 0, ['a0' => 0x151], 2);
assertSame(true, $oJIT->hasTranslation(0), 'The writable memory span has compiled');
assertState(
    runSpan($oInterpreter, 0, ['a0' => 3], 2),
    runSpan($oJIT, 0, ['a0' => 3], 2),
    'Guest store takes effect before the next opcode'
);

// A translated store can also change the displacement of the following DBF.
$aWords = [0x5210, 0x51C9, 0x0001, 0x4E71];
$oInterpreter->replaceOutside(wordsToRAM($aWords, 512));
$oJIT->replaceOutside(wordsToRAM($aWords, 512));
$oJIT->withCode(0, 8);
runSpan($oJIT, 0, ['a0' => 0x100], 1);
runSpan($oJIT, 0, ['a0' => 0x100], 1);
assertSame(true, $oJIT->hasTranslation(0), 'The store and DBF have compiled');
$aInputs = ['a0' => 5, 'd1' => 1];
$aState = runSpan($oInterpreter, 0, $aInputs, 2);
assertSame(6, $aState[1], 'The interpreter uses the new displacement');
assertState($aState, runSpan($oJIT, 0, $aInputs, 2), 'Guest store takes effect before the next extension');

// Clear the line containing a DBF extension. Entries in other cache indices survive.
$oRAM = wordsToRAM([0x4E71, 0x51C8, 0xFFFC, 0x4E72, 0]);
$oRAM->writeWord(0x20, 0x7803);
$oJIT = (new TranslationCPU($oRAM))->withCode(0, $oRAM->getLength());
$oJIT->setRegister('cacr', 1);
foreach ([0, 0, 2, 2, 0x20, 0x20] as $iPC) {
    runSpan($oJIT, $iPC, ['d0' => 0], 1);
}
assertSame(true, $oJIT->hasTranslation(0), 'Span starts in an earlier line');
assertSame(true, $oJIT->hasTranslation(2), 'Second span uses the same extension');
$oJIT->setRegister('caar', 4)->setRegister('cacr', 1 | IRegister::CACR_CLEAR_ENTRY);
assertSame(1, $oJIT->getRegister('cacr'), 'Clear entry command reads back as zero');
assertSame(false, $oJIT->hasTranslation(0), 'Clear line evicts the span covering its extension');
assertSame(false, $oJIT->hasTranslation(2), 'Clear line evicts both overlapping spans');
assertSame(true, $oJIT->hasTranslation(0x20), 'Clear line retains the other entry');
$oJIT->setRegister('cacr', 1 | IRegister::CACR_FREEZE);
runSpan($oJIT, 0, ['d0' => 0], 1);
runSpan($oJIT, 0, ['d0' => 0], 1);
assertSame(false, $oJIT->hasTranslation(0), 'A frozen miss does not compile');
$oRAM->writeWord(0x20, 0x7804);
$aState = runSpan($oJIT, 0x20, [], 1);
assertSame(4, $aState[6], 'Frozen entry cannot execute stale code');
$oJIT->setRegister('cacr', 0);
$oJIT->setRegister('cacr', 1);
foreach ([0, 0] as $iPC) {
    runSpan($oJIT, $iPC, ['d0' => 0, 'sr' => IRegister::SR_MASK_TRACE], 1);
}
assertSame(false, $oJIT->hasTranslation(0), 'Tracing suppresses translation');
foreach ([0, 0] as $iPC) {
    runSpan($oJIT, $iPC, ['d0' => 0, 'sr' => 0], 1);
}
$oJIT->setRegister('cacr', IRegister::CACR_CLEAR_ALL);
assertSame(false, $oJIT->hasTranslation(0), 'Clear all evicts a recompiled span');

// MOVEC D0,CACR followed by MOVEC CACR,D1, using supervisor mode.
$oRAM = wordsToRAM([0x4E7B, 0x0002, 0x4E7A, 0x1002, 0x4E72, 0]);
$oJIT = new TranslationCPU($oRAM);
$oJIT->setRegister('cacr', 0);
$aState = runSpan($oJIT, 0, ['d0' => 1 | IRegister::CACR_CLEAR_ALL, 'sr' => IRegister::SR_MASK_SUPER], 2);
assertSame(8, $aState[1], 'MOVEC instructions consume their extension words');
assertSame(1, $aState[3], 'MOVEC reads CACR without the clear command bit');
assertSame(1, $oJIT->getRegister('cacr'), 'MOVEC enables translation');
$oRAM->writeLong(IVector::VOFS_PRIVILEGE_VIOLATION, 0x40);
$oRAM->writeWord(0x40, 0x4E71);
$oJIT->setRegister('cacr', 0);
foreach ([0x4E7B, 0x4E7A, 0x4E60, 0x4E68] as $iOpcode) {
    $oRAM->writeWord(0, $iOpcode);
    $aInputs = ['sr' => 0, 'ssp' => 0x80, 'usp' => 0x90, 'a0' => 0xA0, 'd0' => 1];
    $aState = runSpan($oJIT, 0, $aInputs, 1);
    assertSame(0, $aState[0], 'A privilege fault spends one attempt without retiring');
    assertSame(0x40, $aState[1], 'A privilege fault takes the privilege violation vector');
    assertSame(0x7A, $oJIT->getRegister('a7'), 'A privilege fault builds one exception frame');
    assertSame(0xA0, $oJIT->getRegister('a0'), 'A privilege fault leaves the address operand unchanged');
    assertSame(0, $oJIT->getRegister('cacr'), 'A privilege fault leaves CACR disabled');

    $aState = runSpan($oJIT, 0, $aInputs, 2);
    assertSame(1, $aState[0], 'Only the exception handler instruction retires');
    assertSame(0x42, $aState[1], 'The exception handler gets the remaining attempt');
}

// A replacement bus can supply different code at exactly the same address.
$oJIT = (new TranslationCPU(new Device\Memory\CodeROM(pack('n*', 0x7001, 0x4E72, 0))))->withCode(0, 6, true);
$oJIT->setRegister('cacr', 1);
runSpan($oJIT, 0, [], 1);
runSpan($oJIT, 0, [], 1);
assertSame(true, $oJIT->hasTranslation(0), 'ROM span has compiled');
$oJIT->replaceOutside(new Device\Memory\CodeROM(pack('n*', 0x7002, 0x4E72, 0)));
assertSame(false, $oJIT->hasTranslation(0), 'Replacing the bus evicts existing translations');
assertSame(2, runSpan($oJIT, 0, [], 1)[2], 'Replacement ROM at the same address is used');
runSpan($oJIT, 0, [], 1);
assertSame(0, $oJIT->translationSlotsUsed(), 'The old cache policy does not apply to a new bus');
$oJIT->withCode(0, 6, true);
$oJIT->setPC(0)->execute();
$oJIT->setPC(0)->execute();
assertSame(true, $oJIT->hasTranslation(0), 'The normal execute entry point uses the translation cache');

// MOVE.B, MOVE.W and MOVE.L D0,(A0) must write through the replacement bus.
$oOldRAM = wordsToRAM([0x1080, 0x3080, 0x2080]);
$oNewRAM = wordsToRAM([0x1080, 0x3080, 0x2080]);
$oJIT = new TranslationCPU($oOldRAM);
$oJIT->replaceOutside($oNewRAM);
foreach ([0x44AABBCC, 0x3344BBCC, 0x11223344] as $iIndex => $iExpected) {
    $oNewRAM->writeLong(0x80, 0xAABBCC);
    $aState = runSpan($oJIT, $iIndex * 2, ['a0' => 0x80, 'd0' => 0x11223344], 1);
    assertSame(1, $aState[0], 'MOVE with a memory destination retires');
    assertSame($iExpected, $oNewRAM->readLong(0x80), 'MOVE writes the destination on the replacement bus');
    assertSame(0, $oOldRAM->readLong(0x80), 'MOVE leaves the old bus untouched');
}

// Processor resets clear the cache and control registers before loading reset vectors.
$oROM = new Device\Memory\CodeROM(pack('n*', 0, 0x00F0, 0, 8, 0x7001, 0x4E72, 0));
$oJIT = (new TranslationCPU($oROM))->withCode(8, 6, true);
foreach (['softReset', 'hardReset'] as $sReset) {
    $oJIT->setRegister('caar', 8);
    runSpan($oJIT, 8, [], 1);
    runSpan($oJIT, 8, [], 1);
    assertSame(true, $oJIT->hasTranslation(8), 'Span has compiled before ' . $sReset);
    $oJIT->setRegister('cacr', IRegister::CACR_FREEZE);
    $oJIT->$sReset();
    assertSame(false, $oJIT->hasTranslation(8), 'Span cleared by ' . $sReset);
    assertSame(IRegister::CACR_ENABLE, $oJIT->getRegister('cacr'), 'Default CACR restored by ' . $sReset);
    assertSame(0, $oJIT->getRegister('caar'), 'CAAR cleared by ' . $sReset);
    assertSame(12, $oJIT->getPC(), 'Reset vector was executed by ' . $sReset);
}

// An unmapped page is not read during compilation. A later mapping can supply its code.
$oMap = new Device\PagedMap(8);
$oMap->add(new Device\Memory\CodeROM(pack('n', 0x7001), 0xFE));
$oJIT = new TranslationCPU($oMap);
$oJIT->setInstructionCache(new InstructionCache([[0xFE, 2, true], [0x100, 6]]));
$oJIT->setRegister('cacr', 1);
runSpan($oJIT, 0xFE, [], 1);
assertSame(0x100, runSpan($oJIT, 0xFE, [], 1)[1], 'Span stops at the page boundary');
assertSame(true, $oJIT->hasTranslation(0xFE), 'Last word on the first page has compiled');
$oMap->add(new Device\Memory\CodeROM(pack('n*', 0x7002, 0x4E72, 0), 0x100));
assertSame(2, runSpan($oJIT, 0xFE, [], 2)[2], 'Subsequent dispatch sees the new page');
runSpan($oJIT, 0x100, [], 1);
assertSame(true, $oJIT->hasTranslation(0x100), 'New mapping gets its own translation');

// An unaligned long write touches code in two pages and an external device reset reuses the RAM address.
$oRAM = new Device\Memory\BinaryRAM(512);
$oRAM->writeWord(0x100, 0x7001);
$oJIT = (new TranslationCPU($oRAM))->withCode(0, 512);
$oJIT->setRegister('cacr', 1);
runSpan($oJIT, 0x100, [], 1);
runSpan($oJIT, 0x100, [], 1);
assertSame(true, $oJIT->hasTranslation(0x100), 'Span has compiled before the cross-page write');
$oRAM->writeLong(0xFE, 0x00007202);
assertSame(2, runSpan($oJIT, 0x100, ['d1' => 0], 1)[3], 'A cross-page write invalidates the second page');
runSpan($oJIT, 0x100, [], 1);
assertSame(true, $oJIT->hasTranslation(0x100), 'Recompiled after the cross-page write');
$oRAM->hardReset();
$oRAM->writeWord(0x100, 0x7203);
assertSame(3, runSpan($oJIT, 0x100, [], 1)[3], 'A device reset invalidates code at a reused address');

class SwitchedCodeBank extends Device\NullDevice
{
    public array $aFetches = [];

    public function __construct(public Device\Memory\BinaryRAM $oRAM)
    {
    }

    public function readWord(int $iAddress): int
    {
        $this->aFetches[] = $iAddress;
        return $this->oRAM->readWord($iAddress);
    }
}

// After the bank shrinks, the taken BNE still loops over the first two words.
$oBank = new SwitchedCodeBank(wordsToRAM([0x4E71, 0x66FC, 0x7001, 0x4E71], 8));
$oJIT->replaceOutside($oBank);
$oJIT->withCode(0, 8);
runSpan($oJIT, 0, ['ccr' => 0], 2);
runSpan($oJIT, 0, ['ccr' => 0], 2);
assertSame(true, $oJIT->hasTranslation(0), 'The original bank has a compiled span');
$oBank->oRAM = wordsToRAM([0x4E71, 0x66FC], 4);
$aState = runSpan($oJIT, 0, ['ccr' => 0], 2);
assertSame(2, $aState[0], 'A bounds failure in an unreachable tail does not terminate execution');
assertSame(0, $aState[1], 'The taken branch stays inside the smaller bank');
assertSame(2, runSpan($oJIT, 0, ['ccr' => 0], 2)[0], 'Compilation can stop at the unreadable word');
assertSame(true, $oJIT->hasTranslation(0), 'The readable prefix has compiled');

// JMP (A0) uses the interpreter, including when its old opcode is replaced.
$oBank->oRAM = wordsToRAM([0x4ED0], 4);
$oJIT->withCode(0, 2);
runSpan($oJIT, 0, ['a0' => 0], 3);
$oBank->aFetches = [];
assertSame(4, runSpan($oJIT, 0, ['a0' => 0], 4)[0], 'A cached rejection can still execute the indirect branch');
assertState([0, 0, 0, 0], $oBank->aFetches, 'A rejected writable opcode is fetched only once per instruction');
$oBank->oRAM->writeWord(0, 0x7003);
assertSame(3, runSpan($oJIT, 0, ['d0' => 0], 1)[2], 'A rewritten rejected opcode is used immediately');
runSpan($oJIT, 0, [], 1);
assertSame(true, $oJIT->hasTranslation(0), 'A supported opcode replacing the rejection can compile');

// Data in a separate page leaves the code unchanged. Check only the words about to execute.
$oBank->oRAM = wordsToRAM([0x5210, 0x5310, 0x7003, 0x4E71], 8);
$oMap = new Device\PagedMap(8);
$oMap->map($oBank, 0, 0xFF);
$oRAM = new Device\Memory\BinaryRAM(256, 0x100);
$oMap->add($oRAM);
$oJIT->replaceOutside($oMap);
$oJIT->withCode(0, 8);
runSpan($oJIT, 0, ['a0' => 0x100], 1);
runSpan($oJIT, 0, ['a0' => 0x100], 1);
assertSame(true, $oJIT->hasTranslation(0), 'The writable span with data accesses has compiled');
$oRAM->writeByte(0x100, 5);
$oBank->aFetches = [];
$aState = runSpan($oJIT, 0, ['a0' => 0x100, 'd0' => 0], 4);
assertState([4, 8, 3], array_slice($aState, 0, 3), 'The writable span retires all four instructions');
assertSame(5, $oRAM->readByte(0x100), 'Both data operations have completed');
assertState([0, 2, 4, 6, 2, 4, 6], $oBank->aFetches, 'Data access does not trigger a full-span reread');

function runFaultingSpan(bool $bTranslate, bool $bAddressFault): array
{
    $oMap = new Device\PagedMap(8);
    $oRAM = new Device\Memory\BinaryRAM(256);
    $oMap->map($oRAM, 0, 0xFF);
    $oMap->add(new Device\Memory\CodeROM(pack('n*', 0x707F, 0x5250, 0x7203, 0x4E72, 0), 0x100));
    if ($bAddressFault) {
        $oDevice = new Device\Adapter\WordAligned(new Device\Memory\BinaryRAM(256, 0x200));
        $oMap->map($oDevice, 0x200, 0xFF);
    }
    $oRAM->writeLong(8, 0x106);
    $oRAM->writeLong(12, 0x106);
    $oCPU = $bTranslate ? new TranslationCPU($oMap) : makeInterpreter($oMap);
    if ($bTranslate) {
        $oCPU->withCode(0x100, 10, true);
        runSpan($oCPU, 0x100, [], 1);
        runSpan($oCPU, 0x100, [], 1);
        assertSame(true, $oCPU->hasTranslation(0x100), 'Faulting test span has compiled');
    }
    $aState = runSpan($oCPU, 0x100, ['a0' => 0x203, 'a7' => 0xF0, 'sr' => IRegister::SR_MASK_SUPER], 2);
    assertSame(1, $aState[0], 'The faulting memory instruction spends the last available attempt');
    assertSame(0x106, $aState[1], 'The exception handler remains ready to run');
    assertSame(0x102, $oRAM->readLong(0xEC), 'Fault frame contains the memory instruction PC');
    assertSame(0x5250, $oRAM->readWord(0xE8), 'Fault frame contains the memory opcode');
    return $aState;
}

foreach ([false, true] as $bAddressFault) {
    assertState(runFaultingSpan(false, $bAddressFault), runFaultingSpan(true, $bAddressFault), 'Memory fault state');
}

// Every short condition uses the same flags and targets as the interpreter.
$oRAM = wordsToRAM([0x6004, 0x7001, 0x6002, 0x7002, 0x4E72, 0]);
$oJITRAM = wordsToRAM([0x6004, 0x7001, 0x6002, 0x7002, 0x4E72, 0]);
$oInterpreter = makeInterpreter($oRAM);
$oJIT = (new TranslationCPU($oJITRAM))->withCode(0, $oJITRAM->getLength());
$oJIT->setRegister('cacr', 1);
for ($iCondition = 2; $iCondition < 16; ++$iCondition) {
    $iOpcode = 0x6004 | ($iCondition << 8);
    $oRAM->writeWord(0, $iOpcode);
    $oJITRAM->writeWord(0, $iOpcode);
    for ($iCCR = 0; $iCCR <= IRegister::CCR_MASK; ++$iCCR) {
        $aInputs = ['d0' => 0, 'ccr' => $iCCR];
        assertState(
            runSpan($oInterpreter, 0, $aInputs, 2),
            runSpan($oJIT, 0, $aInputs, 2),
            sprintf('Short condition %X with flags %X', $iCondition, $iCCR)
        );
    }
    assertSame(true, $oJIT->hasTranslation(0), 'Short condition has compiled');
}

// Change only a decoded extension word. A warm loop must use the new displacement.
$aWords = [0x5280, 0x51C9, 0xFFFC, 0x4E72, 0];
$oRAM = wordsToRAM($aWords);
$oJITRAM = wordsToRAM($aWords);
$oInterpreter = makeInterpreter($oRAM);
$oJIT = (new TranslationCPU($oJITRAM))->withCode(0, $oJITRAM->getLength());
$oJIT->setRegister('cacr', 1);
runSpan($oJIT, 0, ['d1' => 2], 6);
runSpan($oJIT, 0, ['d1' => 2], 6);
assertSame(true, $oJIT->hasTranslation(0), 'DBF span has compiled before patching its extension');
$oRAM->writeWord(4, 2);
$oJITRAM->writeWord(4, 2);
$aInputs = ['d0' => 0, 'd1' => 2];
assertState(
    runSpan($oInterpreter, 0, $aInputs, 3),
    runSpan($oJIT, 0, $aInputs, 3),
    'Writing the DBF extension invalidates the branch target'
);

// Devices can observe the current instruction and change registers between bus accesses.
class ObservedData extends Device\NullDevice
{
    public PH680P0 $oCPU;
    public array $aLog = [];
    public int $iValue = 0;
    public ?Device\IBusAccessible $oReplacement = null;
    public ?\Closure $cOnRead = null;

    public function readByte(int $iAddress): int
    {
        $iD0 = $this->oCPU->getRegister('d0');
        $this->aLog[] = ['read', $this->oCPU->getPC(), $iD0, $iAddress];
        $this->oCPU->setRegister('d0', $iD0 + 1);
        $this->oCPU->setRegister('a0', $iAddress + 1);
        if (null !== $this->oReplacement) {
            $this->oCPU->replaceOutside($this->oReplacement);
        }
        if (null !== $this->cOnRead) {
            ($this->cOnRead)();
        }
        return $this->iValue;
    }

    public function writeByte(int $iAddress, int $iValue): void
    {
        $this->aLog[] = ['write', $this->oCPU->getPC(), $this->oCPU->getRegister('d0'), $iAddress];
        $this->iValue = $iValue;
    }
}

function makeObservedCPU(): ObservedData
{
    $oMap = new Device\PagedMap(8);
    $oMap->add(new Device\Memory\CodeROM(pack('n*', 0x7005, 0x5210, 0x5310, 0x5280, 0x4E72, 0)));
    $oData = new ObservedData();
    $oMap->map($oData, 0x100, 1);
    $oData->oCPU = (new TranslationCPU($oMap))->withCode(0, 12, true);
    return $oData;
}

$oReferenceData = makeObservedCPU();
$oReferenceData->oCPU->setRegister('cacr', 0);
$oTranslatedData = makeObservedCPU();
$oJIT = $oTranslatedData->oCPU;
$oJIT->setRegister('cacr', 1);
runSpan($oJIT, 0, [], 1);
runSpan($oJIT, 0, [], 1);
assertSame(true, $oJIT->hasTranslation(0), 'Bus observation span has compiled');
foreach ([2, 3, 4] as $iBudget) {
    $aState = [];
    foreach ([$oReferenceData, $oTranslatedData] as $oData) {
        $oData->aLog = [];
        $oData->iValue = 0;
        $aState[] = [runSpan($oData->oCPU, 0, ['a0' => 0x100], $iBudget), $oData->aLog, $oData->iValue];
    }
    assertState($aState[0], $aState[1], 'Bus callbacks see the same register values, PC and accesses');
}
$aState = [];
foreach ([$oReferenceData, $oTranslatedData] as $oData) {
    $oData->aLog = [];
    $oData->iValue = 0;
    $oData->oReplacement = new Device\Memory\CodeROM(pack('n*', 0x4E71, 0x4E71, 0x7063, 0x4E72, 0));
    $aState[] = [runSpan($oData->oCPU, 0, ['a0' => 0x100], 3), $oData->aLog, $oData->iValue];
}
assertState($aState[0], $aState[1], 'A bus replacement during a read takes effect after the instruction');
assertSame(99, $aState[1][0][2], 'Next opcode is fetched from the new bus');
assertSame(false, $oJIT->hasTranslation(0), 'Active translation is evicted by the bus callback');

// Clear the cache from a device callback before changing an otherwise immutable range.
$oRAM = wordsToRAM([0x5210, 0x7001]);
$oMap = new Device\PagedMap(8);
$oMap->map($oRAM, 0, 0xFF);
$oMap->map($oTranslatedData, 0x100, 1);
$oTranslatedData->oReplacement = null;
$oJIT->replaceOutside($oMap);
$oJIT->withCode(0, 4, true);
runSpan($oJIT, 0, ['a0' => 0x100], 1);
runSpan($oJIT, 0, ['a0' => 0x100], 1);
assertSame(true, $oJIT->hasTranslation(0), 'The immutable span has compiled before the clear');
$oTranslatedData->cOnRead = function () use ($oJIT, $oRAM): void {
    $oJIT->setRegister('cacr', IRegister::CACR_ENABLE | IRegister::CACR_CLEAR_ALL);
    $oRAM->writeWord(2, 0x7002);
};
assertSame(2, runSpan($oJIT, 0, ['a0' => 0x100], 2)[2], 'A clear during data access stops the old immutable span');

// Re-entrant execution can replace the cache entry before the original span resumes.
$oTranslatedData->cOnRead = null;
$oJIT->withCode(0, 4);
runSpan($oJIT, 0, ['a0' => 0x100], 1);
runSpan($oJIT, 0, ['a0' => 0x100], 1);
$oTranslatedData->cOnRead = function () use ($oJIT, $oRAM, $oTranslatedData): void {
    $iResume = $oJIT->getPC();
    $oTranslatedData->cOnRead = null;
    $oRAM->writeWord(2, 0x7003);
    runSpan($oJIT, 0, ['a0' => 0x100], 1);
    runSpan($oJIT, 0, ['a0' => 0x100], 1);
    assertSame(true, $oJIT->hasTranslation(0), 'The callback installed a replacement translation');
    $oJIT->setPC($iResume);
};
assertSame(3, runSpan($oJIT, 0, ['a0' => 0x100], 2)[2], 'The outer closure checks its own next instruction');
unset($oReferenceData, $oTranslatedData, $oData, $oInterpreter, $oJIT);

// Translated data accesses go through the map, including devices behind adapters.
$oMap = new Device\PagedMap(8);
$oMap->add(new Device\Memory\CodeROM(pack('n*', 0x5290, 0x5252, 0x5352, 0x51C9, 0xFFF8, 0x4E72, 0)));
$oLongRAM = new Device\Memory\BinaryRAM(256, 0x100);
$oByteRAM = new Device\Memory\BinaryRAM(256, 0x200);
$oWrappedRAM = new Device\Memory\BinaryRAM(256, 0x300);
$oMap->map($oLongRAM, 0x100, 0xFF);
$oMap->map($oByteRAM, 0x200, 0xFF);
$oMap->map(new Device\Adapter\WordAligned($oWrappedRAM), 0x300, 0xFF);
$oInterpreter = makeInterpreter($oMap);
$oJIT = (new TranslationCPU($oMap))->withCode(0, 14, true);
runSpan($oJIT, 0, ['a0' => 0x100, 'a2' => 0x200], 1);
runSpan($oJIT, 0, ['a0' => 0x100, 'a2' => 0x200], 1);
assertSame(true, $oJIT->hasTranslation(0), 'The mapped memory loop has compiled');
foreach ([0x200 => $oByteRAM, 0x300 => $oWrappedRAM] as $iAddress => $oLeaf) {
    foreach ([1, 2, 3, 4, 255, 256, 257] as $iBudget) {
        $aResults = [];
        foreach ([$oInterpreter, $oJIT] as $oCPU) {
            $oLongRAM->writeLong(0x100, 1);
            $oLeaf->writeWord($iAddress, 0x7FFF);
            $aState = runSpan($oCPU, 0, ['a0' => 0x100, 'a2' => $iAddress, 'd1' => 0x12340055], $iBudget);
            $aResults[] = [$aState, $oLongRAM->readLong(0x100), $oLeaf->readWord($iAddress)];
        }
        assertState($aResults[0], $aResults[1], 'Mapped RAM and adapter parity at budget ' . $iBudget);
    }
}
unset($oCPU, $oInterpreter);

// ADDQ.L #1,A0 changes the mapping before ADDQ.B #1,(A0).
$oMap = new Device\PagedMap(8);
$oMap->add(new Device\Memory\CodeROM(pack('n*', 0x5288, 0x5210, 0x4E72, 0)));
$oMap->map($oLongRAM, 0x100, 0xFF);
$oMap->map($oByteRAM, 0x200, 0xFF);
$oJIT->replaceOutside($oMap);
$oJIT->withCode(0, 8, true);
$oByteRAM->writeByte(0x200, 0x7F);
runSpan($oJIT, 0, ['a0' => 0x1FF], 1);
runSpan($oJIT, 0, ['a0' => 0x1FF], 2);
assertSame(true, $oJIT->hasTranslation(0), 'A changing address register still compiles');
assertSame(0x80, $oByteRAM->readByte(0x200), 'The memory operand uses the updated address');

// The first instruction after the counted loop continues through the bus.
$oMap = new Device\PagedMap(8);
$oMap->add(new Device\Memory\CodeROM(pack('n*', 0x5280, 0x51C9, 0xFFFC, 0x5290, 0x4E72, 0)));
$oMap->map($oLongRAM, 0x100, 0xFF);
$oJIT->replaceOutside($oMap);
$oJIT->withCode(0, 12, true);
$oLongRAM->writeLong(0x100, 17);
runSpan($oJIT, 0, [], 1);
runSpan($oJIT, 0, [], 1);
$aState = runSpan($oJIT, 0, ['a0' => 0x100, 'd0' => 9, 'd1' => 0], 3);
assertSame(3, $aState[0], 'The counted loop and its RAM successor retire');
assertSame(8, $aState[1], 'The budget ends after the RAM successor');
assertSame(10, $aState[2], 'The counted loop publishes its register result');
assertSame(18, $oLongRAM->readLong(0x100), 'The compiled successor writes through the map');
assertSame(1, $oJIT->translationSlotsUsed(), 'The RAM successor stays in the entry span');
unset($oJIT);

class ObservableROM extends Device\Memory\CodeROM
{
    public array $aFetches = [];

    public function readWord(int $iAddress): int
    {
        $this->aFetches[] = $iAddress;
        return parent::readWord($iAddress);
    }
}

class FaultingROM extends ObservableROM
{
    public function readWord(int $iAddress): int
    {
        if (2 === $iAddress) {
            (new Fault\Access())->raise($iAddress, ISize::WORD, false);
        }
        return parent::readWord($iAddress);
    }
}

$oJIT = (new TranslationCPU(new FaultingROM(pack('n', 0x7001))))->withCode(0, 4);
runSpan($oJIT, 0, [], 1);
$aState = runSpan($oJIT, 0, ['d0' => 0], 1);
assertSame(true, $oJIT->hasTranslation(0), 'A speculative fetch fault ends the span');
assertSame(1, $aState[0], 'The compiled prefix retires before the unreadable word');
assertSame(2, $aState[1], 'The unreadable word remains the next architectural fetch');

$oROM = new ObservableROM(pack('n*', 0x7001, 0x7202, 0x7403));
$oJIT->replaceOutside($oROM);
$oJIT->setRegister('cacr', 1);
for ($i = 0; $i < 3; ++$i) {
    runSpan($oJIT, 0, [], 1);
}
assertSame(false, $oJIT->hasTranslation(0), 'The cache does not infer a code range from a device type');
assertState([0, 0, 0], $oROM->aFetches, 'No speculative reads on a device with observable fetches');

$oJIT->withCode(0, 2, true);
$oROM->aFetches = [];
runSpan($oJIT, 0, [], 1);
runSpan($oJIT, 0, [], 1);
assertSame(true, $oJIT->hasTranslation(0), 'An explicitly configured word can compile');
assertState([0, 0], $oROM->aFetches, 'Compilation stops at the configured range boundary');
runSpan($oJIT, 2, [], 1);
assertState([0, 0, 2], $oROM->aFetches, 'The rest of the same device still uses the bus');

$oROM = new ObservableROM(pack('n', 0x60FE)); // BRA.S back to itself.
$oJIT->replaceOutside($oROM);
$oJIT->withCode(0, 2, true);
runSpan($oJIT, 0, [], 3);
assertSame(true, $oJIT->hasTranslation(0), 'The direct bus can translate the branch loop');
foreach ([
    [new Device\Adapter\WordAligned($oROM), 0],
    [new Device\Adapter\Address24Bit($oROM), 0x1000000],
] as [$oBus, $iPC]) {
    $oROM->aFetches = [];
    $oJIT->replaceOutside($oBus);
    $aState = runSpan($oJIT, $iPC, [], 3);
    assertSame(3, $aState[0], 'The branch loop retires through the adapter');
    assertSame($iPC, $aState[1], 'The adapter preserves the guest branch target');
    assertSame(0, $oJIT->translationSlotsUsed(), 'An unconfigured adapter uses interpreter fetches');
    assertState([0, 0, 0], $oROM->aFetches, 'Every instruction fetch passes through the adapter');

    $oROM->aFetches = [];
    $oJIT->withCode($iPC, 2, true);
    runSpan($oJIT, $iPC, [], 3);
    assertSame(true, $oJIT->hasTranslation($iPC), 'An explicitly configured range can compile behind an adapter');
    assertState([0, 0], $oROM->aFetches, 'The interpreter and compiler both fetch through the adapter');
    $oROM->aFetches = [];
    assertSame($iPC, runSpan($oJIT, $iPC, [], 3)[1], 'The compiled branch retains the CPU-visible address');
    assertState([], $oROM->aFetches, 'A compiled immutable span skips repeated fetches');
}

// A write to one address changes code fetched through a different alias.
$oBus = new Device\Adapter\Address24Bit(wordsToRAM([0x7001]));
$oJIT->replaceOutside($oBus);
$oJIT->withCode(0x1000000, 2);
runSpan($oJIT, 0x1000000, [], 1);
runSpan($oJIT, 0x1000000, [], 1);
assertSame(true, $oJIT->hasTranslation(0x1000000), 'The aliased RAM span has compiled');
$oBus->writeByte(1, 2);
assertSame(2, runSpan($oJIT, 0x1000000, [], 1)[2], 'A write through an alias invalidates the span');

$oROM = new ObservableROM(pack('n*', 0x7000, 0x7201, 0x74FF, 0x5248, 0x4E72, 0));
$oJIT->replaceOutside($oROM);
$oJIT->withCode(0, $oROM->getLength(), true);
$oJIT->setRegister('cacr', 1);
runSpan($oJIT, 0, [], 4);
$oJIT->setRegister('cacr', 1 | IRegister::CACR_FREEZE);
runSpan($oJIT, 0, [], 4);
assertSame(false, $oJIT->hasTranslation(0), 'Freeze prevents a previously seen entry from compiling');
$oJIT->setRegister('cacr', 1);
runSpan($oJIT, 0, [], 4);
assertSame(true, $oJIT->hasTranslation(0), 'Unfreezing permits compilation');
$oROM->aFetches = [];
$oJIT->setRegister('cacr', 1 | IRegister::CACR_FREEZE);
runSpan($oJIT, 0, ['ccr' => IRegister::CCR_MASK, 'a0' => 0xFFFFFFFF], 4);
assertState([], $oROM->aFetches, 'A frozen valid span bypasses opcode fetches');
assertSame(0, $oJIT->getRegister('d0'), 'MOVEQ zero writes zero');
assertSame(1, $oJIT->getRegister('d1'), 'MOVEQ positive writes the immediate');
assertSame(0xFFFFFFFF, $oJIT->getRegister('d2'), 'MOVEQ negative sign extends');
assertSame(0, $oJIT->getRegister('a0'), 'ADDQ.W on An wraps at 32 bits');
assertSame(IRegister::CCR_EXTEND | IRegister::CCR_NEGATIVE, $oJIT->getRegister('ccr'), 'ADDQ.W on An leaves flags alone');
$oJIT->setRegister('cacr', 0);
runSpan($oJIT, 0, [], 1);
assertState([0], $oROM->aFetches, 'Disabled instruction cache uses interpreter fetch');
assertSame(true, $oJIT->hasTranslation(0), 'Disabling retains a valid cached span');

$oROM = new ObservableROM(pack('n*', 0x6602, 0x7001, 0x7002, 0x4E72, 0));
$oJIT->replaceOutside($oROM);
$oJIT->withCode(0, $oROM->getLength(), true);
$oJIT->setRegister('cacr', 1);
runSpan($oJIT, 0, ['ccr' => IRegister::CCR_ZERO], 1);
runSpan($oJIT, 0, ['ccr' => IRegister::CCR_ZERO], 1);
$oROM->aFetches = [];
$oJIT->setRegister('cacr', 1 | IRegister::CACR_FREEZE);
runSpan($oJIT, 0, ['ccr' => 0], 2);
assertSame(2, $oJIT->getRegister('d0'), 'A taken forward branch skips the intervening instruction');
assertState([], $oROM->aFetches, 'A forward branch to an instruction already in the span stays in the closure');

$oJIT->replaceOutside(new Device\Memory\CodeROM(str_repeat(pack('n', 0x4E71), 600)));
$oJIT->withCode(0, 1200, true);
$oJIT->setRegister('cacr', 1);
for ($i = 0; $i < 1200; $i += 2) {
    runSpan($oJIT, $i, [], 1);
    assertSame(false, $oJIT->hasTranslation($i), 'A single visit leaves the entry cold');
}
assertSame(256, $oJIT->translationSlotsUsed(), 'Cold entries share a bounded cache');

echo "Translation tests passed\n";
