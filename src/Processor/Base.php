<?php

/**
 *       _/_/_/    _/_/    _/_/_/   _/    _/  _/_/_/   _/                                                            _/
 *     _/       _/    _/  _/    _/ _/    _/  _/    _/ _/_/_/     _/_/   _/    _/   _/_/_/    _/_/_/  _/_/_/     _/_/_/
 *    _/_/_/     _/_/    _/_/_/   _/_/_/_/  _/_/_/   _/    _/ _/    _/ _/    _/ _/_/      _/    _/  _/    _/ _/    _/
 *   _/    _/ _/    _/  _/       _/    _/  _/       _/    _/ _/    _/ _/    _/     _/_/  _/    _/  _/    _/ _/    _/
 *    _/_/     _/_/    _/       _/    _/  _/       _/    _/   _/_/    _/_/_/  _/_/_/      _/_/_/  _/    _/   _/_/_/
 *
 *   >>>>>>>>>>>>>>>>>>>>>>>>>>>>>>>>>> Damn you, linkedin, what have you started ? <<<<<<<<<<<<<<<<<<<<<<<<<<<<<<<<<<<
 */

declare(strict_types=1);

namespace ABadCafe\G8PHPhousand\Processor;

use ABadCafe\G8PHPhousand\I68KProcessor;
use ABadCafe\G8PHPhousand\Device;

use LogicException;

/**
 * Base class implementation
 */
abstract class Base implements I68KProcessor, IOpcode, Opcode\IPrefix
{
    protected const DEFAULT_CACHE_CONTROL = 0;

    protected Device\IBusAccessible $oOutside;

    use TRegisterUnit;
    use TAddressUnit;
    use TCache;

    use Fault\TProcess; // Faulty process, lol

    use Opcode\Template\TGenerator;
    use Opcode\TMove;
    use Opcode\TLogical;
    use Opcode\TSingleBit;
    use Opcode\TArithmetic;
    use Opcode\TShifter;
    use Opcode\TFlow;
    use Opcode\TSpecial;

    public function __construct(Device\IBusAccessible $oOutside, bool $bCache = false)
    {
        $this->iCacheControlRegister = static::DEFAULT_CACHE_CONTROL;
        $this->initRegIndexes();
        $this->bindOutside($oOutside);

        // Caching affects how some handlers are generated.
        if ($bCache) {
            assert(
                fprintf(STDERR, "CPU: Caching enabled\n") || true
            );
            echo "Enable Caches\n";
            $this->enableJumpCache();
            $this->enableImmediateCache();
        }

        $iStartMem = memory_get_usage();
        $fMark = microtime(true);

        // Install our opcode handlers.
        $this->clearCompilerCache();
        $this->initMoveHandlers();
        $this->initLogicalHandlers();
        $this->initSingleBitHandlers();
        $this->initArithmeticHandlers();
        $this->initShifterHandlers();
        $this->initFlowHandlers();
        $this->initSpecialHandlers();
        $this->clearCompilerCache();

        $fElapsed = microtime(true) - $fMark;
        $iUsedMem = memory_get_usage() - $iStartMem;

        assert(
            (fprintf(
                STDERR,
                "CPU: Handler creation took %.3s, using %d bytes\n",
                $fElapsed,
                $iUsedMem
            ) && $this->reportHandlerStats() >= 0)
        );
    }

    public function softReset(): self
    {
        $this->oOutside->softReset();
        $this->resetState();
        return $this;
    }

    public function hardReset(): self
    {
        $this->oOutside->hardReset();
        $this->resetState();
        return $this;
    }

    public function replaceOutside(Device\IBusAccessible $oOutside)
    {
        $this->bindOutside($oOutside);
        $this->clearInstructionCache();
    }

    protected function bindOutside(Device\IBusAccessible $oOutside): void
    {
        $this->oOutside = $oOutside;
        $this->initEAModes();
        $this->initMoveDstEAModes();
    }

    protected function resetState(): void
    {
        /**
         * Simulate 68010 reset.
         *   Registers d0-d7/a0-a6 are left in an undefined state.
         *   VBR is set to zero
         *   Status Register is set to supervisor mode, with highest priority interrupt mask.
         *   Condition code register cleared.
         *   SSP loaded from address 0
         *   PC loaded from address 4
         */
        $this->iStatusRegister     = IRegister::SR_MASK_SUPER|IRegister::SR_MASK_INT_MASK;
        $this->iConditionRegister  = 0;
        $this->iVectorBaseRegister = 0;
        $this->iCacheControlRegister = static::DEFAULT_CACHE_CONTROL;
        $this->iCacheAddressRegister = 0;
        $this->clearInstructionCache();
        $this->iSupervisorStackPtrRegister =
        $this->oAddressRegisters->iReg7    = $this->oOutside->readLong(
            IVector::VOFS_RESET_INITIAL_INTERRUPT_SP
        );
        $this->iProgramCounter = $this->oOutside->readLong(
            IVector::VOFS_RESET_INITIAL_PC
        );
    }

    /**
     * Helper function for helping transitioning into supervisor state.
     *
     * If we are in the user state, current a7 is saved to the usp and is then reloaded from
     * the ssp. Otherwise, current a7 is synced to the ssp.
     *
     */
    protected function syncSupervisorState()
    {
        if ($this->iStatusRegister & IRegister::SR_MASK_SUPER) {
            $this->iSupervisorStackPtrRegister = $this->oAddressRegisters->iReg7;
        } else {
            $this->iUserStackPtrRegister = $this->oAddressRegisters->iReg7;
            $this->oAddressRegisters->iReg7 = $this->iSupervisorStackPtrRegister;
            $this->iStatusRegister |= IRegister::SR_MASK_SUPER;
        }
    }

    /**
     * Helper function for helping transitioning into user state.
     *
     * If we are in the supervisor state, current a7 is saved to the ssp and is then reloaded from
     * the usp. Otherwise, current a7 is synced to the usp.     *
     */
    protected function syncUserState()
    {
        if ($this->iStatusRegister & IRegister::SR_MASK_SUPER) {
            $this->iSupervisorStackPtrRegister = $this->oAddressRegisters->iReg7;
            $this->oAddressRegisters->iReg7 = $this->iUserStackPtrRegister;
            $this->iStatusRegister &= ~IRegister::SR_MASK_SUPER;
        } else {
            $this->iUserStackPtrRegister = $this->oAddressRegisters->iReg7;
        }
    }

    protected function syncFromStackPointer()
    {
        if ($this->iStatusRegister & IRegister::SR_MASK_SUPER) {
            $this->iSupervisorStackPtrRegister = $this->oAddressRegisters->iReg7;
        } else {
            $this->iUserStackPtrRegister = $this->oAddressRegisters->iReg7;
        }
    }
}
