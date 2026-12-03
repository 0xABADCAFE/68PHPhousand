<?php

use ABadCafe\G8PHPhousand\Processor\IOpcode;

$iImmediate = ($oParams->iOpcode & IOpcode::MASK_IMM_SMALL) >> IOpcode::REG_UP_SHIFT;
$iImmediate = $iImmediate ?: 8;
$bAddressTarget = $oParams->oAdditional->bAddressTarget;
$sSize = $bAddressTarget ? 'Long' : [
    IOpcode::OP_SIZE_B => 'Byte',
    IOpcode::OP_SIZE_W => 'Word',
    IOpcode::OP_SIZE_L => 'Long',
][$oParams->iOpcode & IOpcode::MASK_OP_SIZE];
$sMask = 'ISize::MASK_' . strtoupper($sSize);
$sInverseMask = 'ISize::MASK_INV_' . strtoupper($sSize);
$sRegister = $oParams->oAdditional->sDataRegister ?? null;
$sEA = $oParams->oAdditional->iEffectiveAddress ?? '$iOpcode & IOpcode::MASK_OP_STD_EA';
$sAddress = isset($oParams->oAdditional->iAddressRegister) ?
    '$this->oAddressRegisters->iReg' . $oParams->oAdditional->iAddressRegister : null;
?>
return function(int $iOpcode): void {
<?php if (null !== $sAddress) { ?>
    $iDst = $oBus->read<?= $sSize ?>(<?= $sAddress ?>);
<?php } elseif (null === $sRegister) { ?>
    $oEAMode = $this->aDstEAModes[<?= $sEA ?>];
    $iDst = $oEAMode->read<?= $sSize ?>();
<?php } else { ?>
    $iDst = <?= $sRegister ?> & <?= $sMask ?>;
<?php if ($oParams->oAdditional->bRepeatArithmetic ?? false) { ?>
    $iDst = ($iDst <?= $sOperator ?> <?= $iImmediate ?> * ($iIterations - 1)) & <?= $sMask ?>;
<?php } ?>
<?php } ?>
    $iRes = $iDst <?= $sOperator ?> <?= $iImmediate ?>;
<?php if (!$bAddressTarget && ($oParams->oAdditional->bUpdateCCR ?? true)) { ?>
    $this->updateCCRMath<?= $sSize ?>(<?= $iImmediate ?>, $iDst, $iRes, <?= '+' === $sOperator ? 'true' : 'false' ?>);
<?php } ?>
<?php if (null !== $sAddress) { ?>
    $oBus->write<?= $sSize ?>(<?= $sAddress ?>, $iRes);
<?php } elseif (null === $sRegister) { ?>
    $oEAMode->write<?= $sSize ?>($iRes);
<?php } elseif ('Long' === $sSize) { ?>
    <?= $sRegister ?> = $iRes & <?= $sMask ?>;
<?php } else { ?>
    <?= $sRegister ?> = (<?= $sRegister ?> & <?= $sInverseMask ?>) | ($iRes & <?= $sMask ?>);
<?php } ?>
};
