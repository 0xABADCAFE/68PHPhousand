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

use ABadCafe\G8PHPhousand\Device\IBusAccessible;
use ABadCafe\G8PHPhousand\Device\Memory\IInstructionSource;
use ABadCafe\G8PHPhousand\Device\PagedMap;
use LogicException;

/**
 * Standard implementation
 */
class PH680P0 extends Base
{
    use TTranslation;

    protected const DEFAULT_CACHE_CONTROL = IRegister::CACR_ENABLE;

    private bool $bBusSupportsTranslation;

    protected function bindOutside(IBusAccessible $oOutside): void
    {
        parent::bindOutside($oOutside);
        $this->bBusSupportsTranslation = $oOutside instanceof IInstructionSource || $oOutside instanceof PagedMap;
    }

    public function softReset(): self
    {
        parent::softReset();
        $this->execute();
        return $this;
    }

    public function hardReset(): self
    {
        parent::hardReset();
        $this->execute();
        return $this;
    }

    public function getName(): string
    {
        return 'PH680P0';
    }

    public function execute(): int
    {
        return $this->executeFor(PHP_INT_MAX);
    }

    /** Attempt up to the given number of instructions and return the number retired. */
    public function executeFor(int $iBudget): int
    {
        $iCount = 0;
        $iOpcode = 0;
        try {
            while ($iCount < $iBudget) {
                try {
                    while ($iCount < $iBudget) {
                        if ($this->bBusSupportsTranslation
                            && ($this->iCacheControlRegister & IRegister::CACR_ENABLE)
                            && !($this->iStatusRegister & IRegister::SR_MASK_TRACE)
                            && !$this->jumpCacheEnabled()
                            && !$this->immediateCacheEnabled()
                            && $this->executeTranslation($iCount, $iBudget, $iOpcode)
                        ) {
                            continue;
                        }
                        // A fetch fault has a PC but no instruction word.
                        $iOpcode = -1;
                        $iOpcode = $this->oOutside->readWord($this->iProgramCounter);
                        $this->iProgramCounter += ISize::WORD;
                        if (false === $this->aExactHandler[$iOpcode]($iOpcode)) {
                            --$iBudget;
                            continue;
                        }
                        ++$iCount;
                    }
                    break;
                }
                catch (Fault\Access $oFault) {
                    $this->processAccessError(
                        $oFault,
                        $this->iProgramCounter - ($iOpcode < 0 ? 0 : ISize::WORD),
                        max(0, $iOpcode)
                    );
                }
                catch (Fault\Address $oFault) {
                    $this->processAddressError(
                        $oFault,
                        $this->iProgramCounter - ($iOpcode < 0 ? 0 : ISize::WORD),
                        max(0, $iOpcode)
                    );
                }
                catch (\DivisionByZeroError $oFault) {
                    $this->processZeroDivideError();
                }
                // A fault spends one attempt without retiring the instruction.
                --$iBudget;
            }
        }
        catch (Halted $oHalt) {
            ++$iCount;
            assert(
                fprintf(
                    STDERR,
                    "CPU: Emulation halted by STOP #%d at 0x%08X\n",
                    $oHalt->iImmediate,
                    $this->iProgramCounter - ISize::WORD
                ) || true
            );
        }
        catch (LogicException $oError) {
            echo "Emulation terminated\n";
        }
        return $iCount;
    }
}
