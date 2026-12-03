<?php

declare(strict_types=1);

namespace ABadCafe\G8PHPhousand\Processor;

use ABadCafe\G8PHPhousand\Device\Memory\CodeROM;
use ABadCafe\G8PHPhousand\Device\Memory\IInstructionSource;
use ABadCafe\G8PHPhousand\Device\PagedMap;
use ABadCafe\G8PHPhousand\Processor\Opcode\IFlow;
use ABadCafe\G8PHPhousand\Processor\Opcode\Template\Params;
use Closure;
use UnexpectedValueException;

trait TTranslation
{
    private const TRANSLATION_SLOTS = 256;
    private const TRANSLATION_LENGTH = 24;
    private const TRANSLATION_QUANTUM = 256;

    /** @var array<int, array{pc:int,last:int,source:IInstructionSource,version:int,code:Closure|false|null}> */
    protected array $aTranslations = [];
    protected int $iTranslationEpoch = 0;

    protected function invalidateTranslations(?int $iLine): void
    {
        ++$this->iTranslationEpoch;
        if (null === $iLine) {
            $this->aTranslations = [];
            return;
        }
        foreach ($this->aTranslations as $iSlot => $aEntry) {
            if (($aEntry['pc'] & IInstructionSource::PAGE_MASK) <= $iLine + 3 &&
                ($aEntry['last'] & IInstructionSource::PAGE_MASK) >= $iLine
            ) {
                unset($this->aTranslations[$iSlot]);
            }
        }
    }

    private function executeTranslation(int &$iRetired, int $iBudget, int &$iOpcode): bool
    {
        $iPC = $this->iProgramCounter;
        if (($iPC & 1) || $iPC < 0 || $iPC > ISize::MASK_LONG) {
            return false;
        }
        $iSlot = ($iPC >> 1) & (self::TRANSLATION_SLOTS - 1);
        $aEntry = $this->aTranslations[$iSlot] ?? null;
        $bFrozen = (bool)($this->iCacheControlRegister & IRegister::CACR_FREEZE);
        if (null === $aEntry || $aEntry['pc'] !== $iPC) {
            if (!$bFrozen) {
                $oSource = $this->oOutside instanceof PagedMap ?
                    $this->oOutside->getMappedDevice($iPC) : $this->oOutside;
                if ($oSource instanceof IInstructionSource) {
                    $this->aTranslations[$iSlot] = [
                        'pc' => $iPC,
                        'last' => $iPC + 1,
                        'source' => $oSource,
                        'version' => $oSource->getInstructionVersion($iPC),
                        'code' => false,
                    ];
                }
            }
            return false;
        }

        $oSource = $aEntry['source'];
        $iVersion = $oSource->getInstructionVersion($iPC);
        if ($aEntry['version'] !== $iVersion) {
            $this->aTranslations[$iSlot]['version'] = $iVersion;
            $this->aTranslations[$iSlot]['last'] = $iPC + 1;
            $this->aTranslations[$iSlot]['code'] = false;
            return false;
        }
        $cCode = $aEntry['code'];
        if (false === $cCode && !$bFrozen) {
            $aSpan = $this->compileTranslation($oSource, $iPC);
            $cCode = $aSpan[0] ?? null;
            $this->aTranslations[$iSlot]['code'] = $cCode;
            $this->aTranslations[$iSlot]['last'] = $aSpan[1] ?? $iPC + 1;
        }
        if (!$cCode instanceof Closure) {
            return false;
        }

        $iLimit = $iRetired + min(self::TRANSLATION_QUANTUM, $iBudget - $iRetired);
        $cCode($iRetired, $iLimit, $iOpcode, $oSource, $iVersion, $this->iTranslationEpoch);
        return true;
    }

    /** @return ?array{Closure,int} Closure and last byte covered by the span. */
    protected function compileTranslation(IInstructionSource $oSource, int $iEntry): ?array
    {
        $aInstructions = [];
        $aRegisters = [];
        // The smallest PagedMap page is 256 bytes. Do not fetch through the next mapping.
        $iPageEnd = ($iEntry | IInstructionSource::PAGE_MASK) + 1;
        $iPC = $iEntry;
        while ($iPC < $iPageEnd && count($aInstructions) < self::TRANSLATION_LENGTH) {
            $aOp = $this->decodeTranslationInstruction($oSource, $iPC, $iPageEnd);
            if (null === $aOp) {
                break;
            }
            if (null !== $aOp['reg']) {
                $aRegisters[$aOp['reg']] = true;
            }
            $aInstructions[$iPC] = $aOp;
            $iPC = $aOp['next'];
            if ($aOp['terminal']) {
                break;
            }
        }
        if (!$aInstructions) {
            return null;
        }

        $sLoad = $sSave = '';
        foreach (array_keys($aRegisters) as $iReg) {
            $sLocal = '$iD' . $iReg;
            $sProperty = '$this->oDataRegisters->iReg' . $iReg;
            $sLoad .= "$sLocal = $sProperty;\n";
            $sSave .= "$sProperty = $sLocal;\n";
        }

        $aBranchTargets = [];
        $bUsesBus = false;
        foreach ($aInstructions as $aOp) {
            $bUsesBus = $bUsesBus || $aOp['bus'];
            $iTarget = $aOp['target'];
            if (null !== $iTarget && isset($aInstructions[$iTarget])) {
                $aBranchTargets[$iTarget] = true;
            }
        }

        $sBusExit = ' || $this->iTranslationEpoch !== $iEpoch' .
            ' || !($this->iCacheControlRegister & IRegister::CACR_ENABLE)' .
            ' || ($this->iStatusRegister & IRegister::SR_MASK_TRACE)';
        if (get_class($oSource) !== CodeROM::class) {
            $sBusExit .= ' || $oSource->getInstructionVersion(' . $iEntry . ') !== $iVersion';
        }

        $bLocalsInCPU = false;
        $sCode = ($bUsesBus ? '$oBus = $this->oOutside;' . "\n" : '') . $sLoad;
        foreach ($aInstructions as $iAddress => $aOp) {
            if ($bLocalsInCPU && (!$aOp['bus'] || isset($aBranchTargets[$iAddress]))) {
                $sCode .= $sLoad;
                $bLocalsInCPU = false;
            }
            if (isset($aBranchTargets[$iAddress])) {
                $sCode .= "pc_$iAddress:\n";
            }
            $sExit = $bLocalsInCPU ? 'return;' : 'goto leave;';
            $sCode .= 'if ($iRetired >= $iLimit) { $this->iProgramCounter = ' . $iAddress . "; $sExit }\n";
            if ($aOp['bus']) {
                // A device can inspect CPU state or raise a fault during either access.
                if (!$bLocalsInCPU) {
                    $sCode .= $sSave;
                    $bLocalsInCPU = true;
                }
            }
            if ($aOp['bus'] || null !== $aOp['target']) {
                $sCode .= '$iOpcode = ' . $aOp['opcode'] . ";\n" .
                    '$this->iProgramCounter = ' . ($iAddress + 2) . ";\n";
            }
            $sCode .= $aOp['body'] . "\n" . '++$iRetired;' . "\n";
            if ($aOp['bus']) {
                $sCode .= 'if ($this->iProgramCounter !== ' . $aOp['next'] . $sBusExit . ") { return; }\n";
            }
            $iTarget = $aOp['target'];
            if (null !== $iTarget) {
                if (isset($aBranchTargets[$iTarget])) {
                    $sCode .= 'if ($this->iProgramCounter === ' . $iTarget . ") { goto pc_$iTarget; }\n";
                }
                $sCode .= 'if ($this->iProgramCounter !== ' . $aOp['next'] . ") { goto leave; }\n";
            }
        }

        $sCode .= '$this->iProgramCounter = ' . $iPC . ";\n";
        if ($bLocalsInCPU) {
            $sCode .= "return;\n";
        }
        $sCode .= "leave:\n" . $sSave . "return;\n";
        $cCode = $this->evaluateTemplateCode('return function (' .
            'int &$iRetired, int $iLimit, int &$iOpcode, ' .
            '\\' . IInstructionSource::class . ' $oSource, int $iVersion, int $iEpoch' .
            "): void {\n" . $sCode . '};');

        return [$cCode, $iPC - 1];
    }

    private function decodeTranslationInstruction(IInstructionSource $oSource, int $iPC, int $iPageEnd): ?array
    {
        $iOpcode = $oSource->peekInstructionWord($iPC);
        if (null === $iOpcode || !isset($this->aExactHandler[$iOpcode])) {
            return null;
        }

        $iNext = $iPC + 2;
        $iTarget = $iReg = null;
        $bBus = $bTerminal = false;
        $sTemplate = null;
        $aParams = [];
        $iPrefix = $iOpcode & 0xFF00;
        $iDisp = $iOpcode & IOpcode::MASK_SMALL_DISP;
        if (0x4E71 === $iOpcode) {
            // NOP has an empty interpreter body.
        } elseif (0x7000 === ($iOpcode & 0xF100)) {
            $sTemplate = 'move/moveq';
            $iReg = ($iOpcode & IOpcode::MASK_REG_UPPER) >> IOpcode::REG_UP_SHIFT;
        } elseif (IFlow::OP_DBF === ($iOpcode & 0xFFF8)) {
            $iExtension = $iNext < $iPageEnd ? $oSource->peekInstructionWord($iNext) : null;
            if (null === $iExtension) {
                return null;
            }
            $sTemplate = 'DBcc/dbf';
            $iReg = $iOpcode & IOpcode::MASK_EA_REG;
            $iTarget = ($iNext + Sign::extWord($iExtension)) & ISize::MASK_LONG;
            $aParams['iTarget'] = $iTarget;
            $iNext += 2;
        } elseif (isset(self::BRANCH_TEMPLATES[$iPrefix]) && IFlow::OP_BSR !== $iPrefix && $iDisp > 0 && $iDisp < 255) {
            $sTemplate = 'Bcc/' . self::BRANCH_TEMPLATES[$iPrefix];
            $iTarget = ($iNext + Sign::extByte($iDisp)) & ISize::MASK_LONG;
            $bTerminal = IFlow::OP_BRA === $iPrefix;
        } elseif (0x5000 === ($iOpcode & IOpcode::MASK_OP_LINE) &&
            IOpcode::MASK_OP_SIZE !== ($iOpcode & IOpcode::MASK_OP_SIZE)
        ) {
            $iMode = $iOpcode & IOpcode::MASK_EA_MODE;
            $sTemplate = ($iOpcode & 0x0100) ? 'arithmetic/subq' : 'arithmetic/addq';
            $aParams['bAddressTarget'] = (IOpcode::LSB_EA_A === $iMode);
            $aParams['iEffectiveAddress'] = $iOpcode & IOpcode::MASK_OP_STD_EA;
            if (IOpcode::LSB_EA_D === $iMode) {
                $iReg = $iOpcode & IOpcode::MASK_EA_REG;
            } elseif (IOpcode::LSB_EA_AI === $iMode) {
                $bBus = true;
                $aParams['iAddressRegister'] = $iOpcode & IOpcode::MASK_EA_REG;
            } elseif (IOpcode::LSB_EA_A !== $iMode) {
                return null;
            }
        } else {
            return null;
        }

        if (null !== $iReg) {
            $aParams['sDataRegister'] = '$iD' . $iReg;
        }
        return [
            'opcode' => $iOpcode,
            'reg' => $iReg,
            'body' => null === $sTemplate ? '' : $this->translationBody($iOpcode, $sTemplate, $aParams),
            'bus' => $bBus,
            'target' => $iTarget,
            'terminal' => $bTerminal,
            'next' => $iNext,
        ];
    }

    private function translationBody(int $iOpcode, string $sTemplate, array $aParams): string
    {
        $sStart = 'return function(int $iOpcode): void {';
        $sCode = trim($this->renderTemplateHandler(new Params($iOpcode, 'operation/' . $sTemplate, $aParams), false));
        if (0 !== strpos($sCode, $sStart) || '};' !== substr($sCode, -2)) {
            throw new UnexpectedValueException('Invalid instruction template ' . $sTemplate);
        }
        return substr($sCode, strlen($sStart), -2);
    }
}
