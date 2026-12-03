<?php

declare(strict_types=1);

namespace ABadCafe\G8PHPhousand\Test;

use ABadCafe\G8PHPhousand\Device;
use ABadCafe\G8PHPhousand\Processor\IRegister;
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
        foreach ($this->aTranslations as $aEntry) {
            if ($aEntry['pc'] === $iPC && $aEntry['code'] instanceof \Closure) {
                return true;
            }
        }
        return false;
    }

    public function translationSlotsUsed(): int
    {
        return count($this->aTranslations);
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
$oJIT = new TranslationCPU(wordsToRAM($aWords));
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
$oJIT = new TranslationCPU(wordsToRAM($aWords));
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

// BRA.S to a different span; MOVEQ #127,D0 clears the original NZVC flags.
$aWords = [0x6004, 0x4E72, 0, 0x707F, 0x4E72, 0];
$oInterpreter = makeInterpreter(wordsToRAM($aWords));
$oJIT = new TranslationCPU(wordsToRAM($aWords));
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
$oJIT = new TranslationCPU($oJITRAM);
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

// A translated memory operation modifies the next instruction before it is fetched.
$aWords = [0x5210, 0x7201, 0x4E72, 0];
$oInterpreter = makeInterpreter(wordsToRAM($aWords, 512));
$oJIT = new TranslationCPU(wordsToRAM($aWords, 512));
$oJIT->setRegister('cacr', 1);
runSpan($oJIT, 0, ['a0' => 0x151], 2);
runSpan($oJIT, 0, ['a0' => 0x151], 2);
assertSame(true, $oJIT->hasTranslation(0), 'Memory span has compiled');
assertState(
    runSpan($oInterpreter, 0, ['a0' => 3], 2),
    runSpan($oJIT, 0, ['a0' => 3], 2),
    'Guest store takes effect before the next opcode'
);

// Clear the line containing a DBF extension. Entries in other cache indices survive.
$oRAM = wordsToRAM([0x4E71, 0x51C8, 0xFFFC, 0x4E72, 0]);
$oRAM->writeWord(0x20, 0x7803);
$oJIT = new TranslationCPU($oRAM);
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
$oJIT = new TranslationCPU(new Device\Memory\CodeROM(pack('n*', 0x7001, 0x4E72, 0)));
$oJIT->setRegister('cacr', 1);
runSpan($oJIT, 0, [], 1);
runSpan($oJIT, 0, [], 1);
assertSame(true, $oJIT->hasTranslation(0), 'ROM span has compiled');
$oJIT->replaceOutside(new Device\Memory\CodeROM(pack('n*', 0x7002, 0x4E72, 0)));
assertSame(false, $oJIT->hasTranslation(0), 'Replacing the bus evicts existing translations');
assertSame(2, runSpan($oJIT, 0, [], 1)[2], 'Replacement ROM at the same address is used');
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
$oJIT = new TranslationCPU(new Device\Memory\CodeROM(pack('n*', 0, 0x00F0, 0, 8, 0x7001, 0x4E72, 0)));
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
$oJIT = new TranslationCPU($oRAM);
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
$oJIT = new TranslationCPU($oJITRAM);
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
$oJIT = new TranslationCPU($oJITRAM);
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

    public function readByte(int $iAddress): int
    {
        $iD0 = $this->oCPU->getRegister('d0');
        $this->aLog[] = ['read', $this->oCPU->getPC(), $iD0, $iAddress];
        $this->oCPU->setRegister('d0', $iD0 + 1);
        $this->oCPU->setRegister('a0', $iAddress + 1);
        if (null !== $this->oReplacement) {
            $this->oCPU->replaceOutside($this->oReplacement);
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
    $oData->oCPU = new TranslationCPU($oMap);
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
unset($oReferenceData, $oTranslatedData, $oData, $oInterpreter, $oJIT);

class ObservableROM extends Device\Memory\CodeROM
{
    public array $aFetches = [];

    public function readWord(int $iAddress): int
    {
        $this->aFetches[] = $iAddress;
        return parent::readWord($iAddress);
    }
}

$oROM = new ObservableROM(pack('n*', 0x7001, 0x7202, 0x7403));
$oJIT = new TranslationCPU($oROM);
$oJIT->setRegister('cacr', 1);
for ($i = 0; $i < 3; ++$i) {
    runSpan($oJIT, 0, [], 1);
}
assertSame(false, $oJIT->hasTranslation(0), 'A device subclass must expressly offer side-effect-free fetches');
assertState([0, 0, 0], $oROM->aFetches, 'No speculative reads on a device with observable fetches');

class FetchCountingROM extends ObservableROM
{
    public function peekInstructionWord(int $iAddress): ?int
    {
        return $iAddress >= 0 && $iAddress < $this->getLength() ?
            Device\Memory\CodeROM::readWord($iAddress) : null;
    }
}

$oROM = new FetchCountingROM(pack('n', 0x60FE)); // BRA.S back to itself.
$oJIT = new TranslationCPU($oROM);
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
    assertSame(0, $oJIT->translationSlotsUsed(), 'An adapter does not populate the translation cache');
    assertState([0, 0, 0], $oROM->aFetches, 'Every instruction fetch passes through the adapter');
}
$oJIT->replaceOutside($oROM);
runSpan($oJIT, 0, [], 3);
assertSame(true, $oJIT->hasTranslation(0), 'Replacing the adapter with a direct bus restores translation');

$oROM = new FetchCountingROM(pack('n*', 0x7000, 0x7201, 0x74FF, 0x5248, 0x4E72, 0));
$oJIT = new TranslationCPU($oROM);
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

$oROM = new FetchCountingROM(pack('n*', 0x6602, 0x7001, 0x7002, 0x4E72, 0));
$oJIT = new TranslationCPU($oROM);
$oJIT->setRegister('cacr', 1);
runSpan($oJIT, 0, ['ccr' => IRegister::CCR_ZERO], 1);
runSpan($oJIT, 0, ['ccr' => IRegister::CCR_ZERO], 1);
$oROM->aFetches = [];
$oJIT->setRegister('cacr', 1 | IRegister::CACR_FREEZE);
runSpan($oJIT, 0, ['ccr' => 0], 2);
assertSame(2, $oJIT->getRegister('d0'), 'A taken forward branch skips the intervening instruction');
assertState([], $oROM->aFetches, 'A forward branch to an instruction already in the span stays in the closure');

$oJIT = new TranslationCPU(new Device\Memory\CodeROM(str_repeat(pack('n', 0x4E71), 600)));
$oJIT->setRegister('cacr', 1);
for ($i = 0; $i < 1200; $i += 2) {
    runSpan($oJIT, $i, [], 1);
    assertSame(false, $oJIT->hasTranslation($i), 'A single visit leaves the entry cold');
}
assertSame(256, $oJIT->translationSlotsUsed(), 'Cold entries share a bounded cache');

echo "Translation tests passed\n";
