<?php

/**
 * DBF
 *
 */

assert(!empty($oParams), new \LogicException());

$sRegister = $oParams->oAdditional->sDataRegister ?? '$iReg';
?>
return function(int $iOpcode): void {
<?php if (!isset($oParams->oAdditional->sDataRegister)) { ?>
    $iReg   = &$this->oDataRegisters->aIndex[$iOpcode & IEffectiveAddress::MASK_BASE_REG];
<?php } ?>
    $iCount = ((<?= $sRegister ?> & ISize::MASK_WORD) - 1) & ISize::MASK_WORD;
    <?= $sRegister ?> = (<?= $sRegister ?> & ISize::MASK_INV_WORD) | $iCount;

    if (0xFFFF === $iCount) {
        $this->iProgramCounter = ($this->iProgramCounter + ISize::WORD) & ISize::MASK_LONG;
    } else {
<?php
if (isset($oParams->oAdditional->iTarget)) {
?>
        $this->iProgramCounter = <?= $oParams->oAdditional->iTarget ?>;
<?php
} elseif ($oParams->oAdditional->bUseJumpCache) {
?>
        $this->iProgramCounter = $this->aJumpCache[$this->iProgramCounter] ?? (
            $this->aJumpCache[$this->iProgramCounter] = (
                (
                    $this->iProgramCounter + Sign::extWord(
                        $this->oOutside->readWord($this->iProgramCounter)
                    )
                ) & ISize::MASK_LONG
            )
        );
<?php
} else {
?>
        $this->iProgramCounter = (
            $this->iProgramCounter + Sign::extWord($this->oOutside->readWord(
                $this->iProgramCounter
            ))
        ) & ISize::MASK_LONG;
<?php
}
?>
    }
};

