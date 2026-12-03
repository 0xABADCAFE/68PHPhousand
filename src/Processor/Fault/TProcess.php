<?php

/**
 *       _/_/_/    _/_/    _/_/_/   _/    _/  _/_/_/   _/                                                            _/
 *     _/       _/    _/  _/    _/ _/    _/  _/    _/ _/_/_/     _/_/   _/    _/   _/_/_/    _/_/_/  _/_/_/     _/_/_/
 *    _/_/_/     _/_/    _/_/_/   _/_/_/_/  _/_/_/   _/    _/ _/    _/ _/    _/ _/_/      _/    _/  _/    _/ _/    _/
 *   _/    _/ _/    _/  _/       _/    _/  _/       _/    _/ _/    _/ _/    _/     _/_/  _/    _/  _/    _/ _/    _/
 *    _/_/     _/_/    _/       _/    _/  _/       _/    _/   _/_/    _/_/_/  _/_/_/      _/_/_/  _/    _/   _/_/_/
 *
 *   >>>>>>>>>>>>>>>>>>>>>>>>>>>>>>>>>> Damn you, linkedin, what have you started ? <<<<<<<<<<<<<<<<<<<<<<<<<<<<<<<<<<<
 *
 *
 * TODO - Everywhere where the CCR is modified sequentially, we need to ensure that
 * any operands have been fetched since access may trigger an access error. The CCR
 * must be unaffected.
 */

declare(strict_types=1);

namespace ABadCafe\G8PHPhousand\Processor\Fault;

use ABadCafe\G8PHPhousand\Processor\ISize;
use ABadCafe\G8PHPhousand\Processor\IRegister;
use ABadCafe\G8PHPhousand\Processor\IVector;

/**
 * Mixin of helper logic for dealing with faults
 */
trait TProcess
{
    protected function beginStackFrame(int $iProgramCounter)
    {
        $this->oAddressRegisters->iReg7 -= ISize::LONG;
        $this->oOutside->writeLong(
            $this->oAddressRegisters->iReg7,
            $iProgramCounter
        );

        $this->oAddressRegisters->iReg7 -= ISize::WORD;
        $this->oOutside->writeWord(
            $this->oAddressRegisters->iReg7,
            ($this->iStatusRegister << 8) |
            ($this->iConditionRegister)
        );
    }

    /** Enter the exception handler and report that the opcode did not retire. */
    protected function processPrivilegeViolation(): false
    {
        $this->syncSupervisorState();
        $this->beginStackFrame($this->iProgramCounter);
        $this->iProgramCounter = $this->oOutside->readLong(
            $this->iVectorBaseRegister + IVector::VOFS_PRIVILEGE_VIOLATION
        );
        return false;
    }

    protected function processZeroDivideError()
    {
        $this->syncSupervisorState();
        $this->iConditionRegister &= IRegister::CCR_EXTEND;
        $this->beginStackFrame($this->iProgramCounter);
        $this->iProgramCounter = $this->oOutside->readLong(
            $this->iVectorBaseRegister + IVector::VOFS_INTEGER_DIVIDE_BY_ZERO
        );
    }

    protected function prepareUserTrap(int $iTrapNumber)
    {
        assert(
            0 === ($iTrapNumber & ~0xF),
            new \LogicException('Invalid TRAP number')
        );

        $this->syncSupervisorState();
        $this->beginStackFrame($this->iProgramCounter);
        $this->iProgramCounter = $this->oOutside->readLong(
            $this->iVectorBaseRegister + ($iTrapNumber << 2) + IVector::VOFS_TRAP_USER
        );
    }

    /**
     * TODO - validate the expected frame format
     */
    protected function processAccessError(Access $oFault, int $iPCAddress, int $iOpcode)
    {
        $this->syncSupervisorState(); // Transition to supervisor mode

        $this->beginStackFrame($iPCAddress);

        // Extended frame data

        // Faulting instruction
        $this->oOutside->writeWord(
            ($this->oAddressRegisters->iReg7 -= ISize::WORD),
            $iOpcode
        );

        // Access address
        $this->oOutside->writeLong(
            ($this->oAddressRegisters->iReg7 -= ISize::LONG),
            $oFault->iAddress
        );

        // Allocate Exception Frame (14 bytes)
        $this->oAddressRegisters->iReg7 -= 2;

        // TODO - populate it with the remaining

        // Reload the PC from vector 0xC (AccessError), include VBR
        $this->iProgramCounter = $this->oOutside->readLong(
            $this->iVectorBaseRegister + IVector::VOFS_ACCESS_FAULT
        );
    }

    protected function processAddressError(Address $oFault, int $iPCAddress, int $iOpcode)
    {
        $this->syncSupervisorState(); // Transition to supervisor mode

        $this->beginStackFrame($iPCAddress);

        // Extended frame data

        // Faulting instruction
        $this->oOutside->writeWord(
            ($this->oAddressRegisters->iReg7 -= ISize::WORD),
            $iOpcode
        );

        // Access address
        $this->oOutside->writeLong(
            ($this->oAddressRegisters->iReg7 -= ISize::LONG),
            $oFault->iAddress
        );

        // Allocate Exception Frame (14 bytes)
        $this->oAddressRegisters->iReg7 -= 2;

        // TODO - populate it with the remaining

        // Reload the PC from vector 0xC (AddressError), include VBR
        $this->iProgramCounter = $this->oOutside->readLong(
            $this->iVectorBaseRegister + IVector::VOFS_ADDRESS_ERROR
        );
    }
}
