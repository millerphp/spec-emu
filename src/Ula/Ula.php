<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Ula;

/**
 * The ULA (Uncommitted Logic Array) — the Spectrum's custom chip. It is the
 * other half of the machine's soul alongside the Z80, and the reason a
 * cycle-exact emulator is hard: the ULA and CPU share the lower RAM bus, so
 * the ULA *contends* (delays) CPU access to 0x4000-0x7FFF and IO port 0xFE
 * while it is drawing the screen.
 *
 * Responsibilities, built out across Articles 4-6 and 8:
 *   - Generate the 50 Hz maskable interrupt (Article 4).
 *   - Model contended-memory / contended-IO timing (Article 4).
 *   - Drive the display: read screen + attribute RAM (Article 5).
 *   - Read the keyboard matrix and EAR (tape) via port 0xFE (Articles 6, 9).
 *   - Drive the beeper via port 0xFE bit 4 (Article 8).
 *   - Hold the border colour (Article 5).
 *
 * A full PAL frame is 69888 T-states at a 3.5 MHz CPU clock, i.e. 50.08 Hz.
 */
final class Ula
{
    public const int TSTATES_PER_FRAME = 69888;

    public int $borderColour = 7;
}
