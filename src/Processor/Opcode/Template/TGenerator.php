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

namespace ABadCafe\G8PHPhousand\Processor\Opcode\Template;

use ABadCafe\G8PHPhousand\Processor\TCache;
use Closure;

trait TGenerator
{
    use TCache;

    /** @var array<string, callable> */
    protected array $aCompilerCache = [];

    protected function clearCompilerCache(): void
    {
        $this->aCompilerCache = [];
    }

    /**
     * Compiles a handler from a template.
     */
    protected function compileTemplateHandler(Params $oParams): callable
    {
        $sCode = $this->renderTemplateHandler($oParams);
        $sHash = sha1($sCode);

        if ($oParams->bDumpCode) {
            printf("\n%s()\n$%4X : %s => %s\n", __METHOD__, $oParams->iOpcode, $sHash, $sCode);
        }
        return $this->aCompilerCache[$sHash] ?? ($this->aCompilerCache[$sHash] = $this->evaluateTemplateCode($sCode));
    }

    protected function evaluateTemplateCode(string $sCode): Closure
    {
        return eval('namespace ' . Params::EXECUTION_NAMESPACE . ";\n" . $sCode);
    }

    protected function renderTemplateHandler(Params $oParams, bool $bUseCaches = true): string
    {
        // Depending on whether the jump/immediate caches are enabled
        // we might generate different code. Add the status of those now.
        $oParams->oAdditional->bUseJumpCache      = $bUseCaches && $this->jumpCacheEnabled();
        $oParams->oAdditional->bUseImmediateCache = $bUseCaches && $this->immediateCacheEnabled();

        ob_start();
        try {
            include $oParams->sPath;
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
