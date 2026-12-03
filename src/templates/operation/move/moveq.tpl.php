<?php

use ABadCafe\G8PHPhousand\Processor\ISize;
use ABadCafe\G8PHPhousand\Processor\Sign;

$iImmediate = $oParams->iOpcode & ISize::MASK_BYTE;
$bSpecialised = isset($oParams->oAdditional->sDataRegister);
$sRegister = $oParams->oAdditional->sDataRegister ??
    '$this->oDataRegisters->aIndex[($iOpcode & IOpcode::MASK_REG_UPPER) >> IOpcode::REG_UP_SHIFT]';
$sImmediate = $bSpecialised ? (string)$iImmediate : '($iOpcode & ISize::MASK_BYTE)';
?>
return function(int $iOpcode): void {
<?php if (0 === $iImmediate) { ?>
    <?= $sRegister ?> = 0;
    $this->iConditionRegister = ($this->iConditionRegister & IRegister::CCR_EXTEND) | IRegister::CCR_ZERO;
<?php } elseif ($iImmediate < 128) { ?>
    <?= $sRegister ?> = <?= $sImmediate ?>;
    $this->iConditionRegister &= IRegister::CCR_EXTEND;
<?php } else { ?>
    <?= $sRegister ?> = <?= $bSpecialised ?
        (Sign::extByte($iImmediate) & ISize::MASK_LONG) : "Sign::extByte($sImmediate) & ISize::MASK_LONG" ?>;
    $this->iConditionRegister = ($this->iConditionRegister & IRegister::CCR_EXTEND) | IRegister::CCR_NEGATIVE;
<?php } ?>
};
