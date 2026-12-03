<?php

declare(strict_types=1);

namespace ABadCafe\G8PHPhousand\Processor;

use ABadCafe\G8PHPhousand\Processor\Opcode\IFlow;
use ABadCafe\G8PHPhousand\Processor\Opcode\Template\Params;
use Closure;
use UnexpectedValueException;

trait TTranslation
{
    private const TRANSLATION_LENGTH = 24;
    private const TRANSLATION_QUANTUM = 256;

    protected ?InstructionCache $oInstructionCache = null;
    private ?Closure $cCompileTranslation = null;

    /** Attach a cache configured for the current outside bus. */
    public function setInstructionCache(?InstructionCache $oCache): self
    {
        $this->oInstructionCache = null === $oCache ? null : clone $oCache;
        return $this;
    }

    protected function invalidateTranslations(?int $iLine): void
    {
        $this->oInstructionCache?->clear($iLine);
    }

    private function executeTranslation(int &$iRetired, int $iBudget, int &$iOpcode): bool
    {
        $oCache = $this->oInstructionCache;
        $mCode = $oCache->getTranslation(
            $this->oOutside,
            $this->iProgramCounter,
            (bool)($this->iCacheControlRegister & IRegister::CACR_FREEZE),
            $this->cCompileTranslation ??= $this->compileTranslation(...)
        );
        if (!$mCode instanceof Closure) {
            $iOpcode = $mCode ?? -1;
            return false;
        }

        $iLimit = $iRetired + min(self::TRANSLATION_QUANTUM, $iBudget - $iRetired);
        $mCode($iRetired, $iLimit, $iOpcode, $oCache, $oCache->iEpoch);
        return true;
    }

    /** @return ?array{Closure,int} Closure and last byte covered by the span. */
    protected function compileTranslation(Closure $cReadWord, int $iEntry, int $iEnd, bool $bImmutable): ?array
    {
        $aInstructions = [];
        $aRegisters = [];
        $iPC = $iEntry;
        while ($iPC < $iEnd && count($aInstructions) < self::TRANSLATION_LENGTH) {
            $aOp = $this->decodeTranslationInstruction($cReadWord, $iPC, $iEnd);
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

        $sBusExit = ' || $this->oInstructionCache !== $oCache' .
            ' || $oCache->iEpoch !== $iEpoch' .
            ' || !($this->iCacheControlRegister & IRegister::CACR_ENABLE)' .
            ' || ($this->iStatusRegister & IRegister::SR_MASK_TRACE)';
        $bValidateAfterBus = $bUsesBus && !$bImmutable;

        $bLocalsInCPU = false;
        $sCode = ($bUsesBus ? '$oBus = $this->oOutside;' . "\n" : '') . $sLoad;
        if ($bValidateAfterBus) {
            // The entry snapshot is valid until a device can change code or its mapping.
            $sCode .= '$bCheckCode = false;' . "\n";
        }
        $sCode .= $this->emitCountedLoop($aInstructions, $iEntry, $aBranchTargets);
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
            if ($bValidateAfterBus) {
                $sExtension = null === $aOp['extension'] ? '' : ', ' . $aOp['extension'];
                $sCode .= 'if ($bCheckCode && !$oCache->matchesInstruction($oBus, ' .
                    $iAddress . ', ' . $aOp['opcode'] . $sExtension . ')) { $this->iProgramCounter = ' .
                    $iAddress . "; $sExit }\n";
            }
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
            $sCode .= $this->translationBody($aOp) . "\n" . '++$iRetired;' . "\n";
            if ($aOp['bus']) {
                $sCode .= 'if ($this->iProgramCounter !== ' . $aOp['next'] . $sBusExit . ") { return; }\n";
                if ($bValidateAfterBus) {
                    $sCode .= '$bCheckCode = true;' . "\n";
                }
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
            'int &$iRetired, int $iLimit, int &$iOpcode, InstructionCache $oCache, int $iEpoch' .
            "): void {\n" . $sCode . '};');

        return [$cCode, $iPC - 1];
    }

    private function emitCountedLoop(array $aInstructions, int $iEntry, array &$aBranchTargets): string
    {
        $aBody = [];
        $aWritten = [];
        $aBranch = null;
        foreach ($aInstructions as $aOp) {
            if (null !== $aOp['target']) {
                $aBranch = $aOp;
                break;
            }
            // Quick arithmetic on Dn replaces every flag and has no observable intermediate state.
            if (null === $aOp['reg'] || !isset($aOp['params']['bAddressTarget'])) {
                return '';
            }
            $aBody[] = $aOp;
            $aWritten[$aOp['reg']] = true;
        }
        if (!$aBody || null === $aBranch || $aBranch['target'] !== $iEntry ||
            ($aBranch['opcode'] & 0xFFF8) !== IFlow::OP_DBF || isset($aWritten[$aBranch['reg']])
        ) {
            return '';
        }

        $aLast = array_pop($aBody);
        $iCost = count($aBody) + 2;
        $bIndependent = count($aWritten) === count($aBody) + 1;
        $aParams = ['bRepeatArithmetic' => $bIndependent, 'bUpdateCCR' => false];
        $sPrefix = '';
        foreach ($aBody as $aOp) {
            $sPrefix .= $this->translationBody($aOp, $aParams) . "\n";
        }
        $sBody = '';
        if (!$bIndependent) {
            $sIteration = $sPrefix . $this->translationBody($aLast, $aParams);
            $sBody = 'for ($iLeft = $iIterations - 1; $iLeft > 0; --$iLeft) {' . "\n$sIteration\n}\n";
        }
        $sBody .= $sPrefix . $this->translationBody($aLast, ['bRepeatArithmetic' => $bIndependent]);

        $sCounter = '$iD' . $aBranch['reg'];
        $iFallThrough = $aBranch['next'] & ISize::MASK_LONG;
        $sContinue = '';
        if (isset($aInstructions[$iFallThrough])) {
            $aBranchTargets[$iFallThrough] = true;
            $sContinue = "if (\$iTrips === \$iIterations && \$iRetired < \$iLimit) { goto pc_$iFallThrough; }\n";
        }
        return <<<PHP
if (\$iLimit - \$iRetired >= $iCost) {
    \$iTrips = ($sCounter & ISize::MASK_WORD) + 1;
    \$iIterations = min(\$iTrips, intdiv(\$iLimit - \$iRetired, $iCost));
    $sBody
    $sCounter = ($sCounter & ISize::MASK_INV_WORD) | ((\$iTrips - \$iIterations - 1) & ISize::MASK_WORD);
    \$iRetired += \$iIterations * $iCost;
    $sContinue
    \$this->iProgramCounter = \$iTrips === \$iIterations ? $iFallThrough : $iEntry;
    goto leave;
}

PHP;
    }

    private function decodeTranslationInstruction(Closure $cReadWord, int $iPC, int $iEnd): ?array
    {
        $iOpcode = $cReadWord($iPC);
        if (null === $iOpcode || !isset($this->aExactHandler[$iOpcode])) {
            return null;
        }

        $iNext = $iPC + 2;
        $iTarget = $iReg = $iExtension = null;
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
            $iExtension = $iNext < $iEnd ? $cReadWord($iNext) : null;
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
            'extension' => $iExtension,
            'reg' => $iReg,
            'template' => $sTemplate,
            'params' => $aParams,
            'bus' => $bBus,
            'target' => $iTarget,
            'terminal' => $bTerminal,
            'next' => $iNext,
        ];
    }

    private function translationBody(array $aOp, array $aOverrides = []): string
    {
        if (null === $aOp['template']) {
            return '';
        }
        $sStart = 'return function(int $iOpcode): void {';
        $oParams = new Params($aOp['opcode'], 'operation/' . $aOp['template'], $aOverrides + $aOp['params']);
        $sCode = trim($this->renderTemplateHandler($oParams, false));
        if (0 !== strpos($sCode, $sStart) || '};' !== substr($sCode, -2)) {
            throw new UnexpectedValueException('Invalid instruction template ' . $aOp['template']);
        }
        return substr($sCode, strlen($sStart), -2);
    }
}
