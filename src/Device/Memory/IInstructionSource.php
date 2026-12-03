<?php

declare(strict_types=1);

namespace ABadCafe\G8PHPhousand\Device\Memory;

use ABadCafe\G8PHPhousand\Device\IBusAccessible;

/** Ordinary memory whose instruction fetches have no observable bus effects. */
interface IInstructionSource extends IBusAccessible
{
    public const PAGE_SHIFT = 8;
    public const PAGE_MASK = (1 << self::PAGE_SHIFT) - 1;

    /** Return an aligned word without side effects, or null outside the readable range. */
    public function peekInstructionWord(int $iAddress): ?int;

    /** Change this version whenever a write or reset may change an instruction in the address's 256-byte page. */
    public function getInstructionVersion(int $iAddress): int;
}
