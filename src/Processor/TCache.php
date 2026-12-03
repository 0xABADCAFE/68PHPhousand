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

/**
 * Trait for opcode handler
 */
trait TCache
{
    /** @var array<int, int> */
    protected ?array $aJumpCache = null;

    /** @var array<int, int> */
    protected ?array $aImmediateCache = null;

    protected function enableJumpCache()
    {
        $this->aJumpCache = [];
    }

    protected function enableImmediateCache()
    {
        $this->aImmediateCache = [];
    }

    protected function jumpCacheEnabled(): bool
    {
        return null !== $this->aJumpCache;
    }

    protected function immediateCacheEnabled(): bool
    {
        return null !== $this->aImmediateCache;
    }

    protected function writeCacheControl(int $iValue): void
    {
        $this->iCacheControlRegister = $iValue & (IRegister::CACR_ENABLE | IRegister::CACR_FREEZE);
        if ($iValue & IRegister::CACR_CLEAR_ALL) {
            $this->clearInstructionCache();
        } elseif ($iValue & IRegister::CACR_CLEAR_ENTRY) {
            $this->clearInstructionCache($this->iCacheAddressRegister & 0xFC);
        }
    }

    protected function clearInstructionCache(?int $iLine = null): void
    {
        if ($this->jumpCacheEnabled()) {
            $this->aJumpCache = [];
        }
        if ($this->immediateCacheEnabled()) {
            $this->aImmediateCache = [];
        }
        $this->invalidateTranslations($iLine);
    }

    protected function invalidateTranslations(?int $iLine): void
    {
    }
}
