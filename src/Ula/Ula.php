<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Ula;

use PhpArch\Spectrum\Io\Keyboard;

/**
 * The ULA (Uncommitted Logic Array) — the Spectrum's custom chip, and the
 * reason cycle-exact emulation is hard.
 *
 * This article gives it three jobs:
 *
 *  1. TIMING. A PAL frame is 69888 T-states (50.08 Hz at 3.5 MHz). The ULA
 *     raises the maskable interrupt once per frame; the machine's frame loop
 *     drives that.
 *
 *  2. CONTENDED MEMORY. The CPU and the ULA share the bus to the lower 16 KB
 *     of RAM (0x4000-0x7FFF). While the ULA is fetching the 256x192 display it
 *     stalls any CPU access to that RAM. The delay depends on exactly which
 *     T-state within a scanline the access falls on, following the repeating
 *     pattern 6,5,4,3,2,1,0,0 across the 128 T-states of pixel fetch. We
 *     precompute a delay for every T-state of the frame once, in the ctor.
 *
 *  3. I/O. Port 0xFE (any even port) is the ULA: writing sets the border
 *     colour (bits 0-2), the MIC bit (3) and the speaker/beeper bit (4);
 *     reading returns the keyboard matrix (bits 0-4) and the EAR/tape bit (6).
 *
 * The floating-bus read (unclaimed odd ports) arrives in Article 5, the
 * beeper in Article 8, and tape EAR/MIC in Article 9.
 */
final class Ula
{
    public const int TSTATES_PER_FRAME = 69888;

    // 48K PAL display geometry, in T-states.
    private const int CYCLES_PER_LINE = 224;
    private const int DISPLAY_LINES = 192;
    private const int PIXEL_FETCH_CYCLES = 128;

    /**
     * T-state of the first contended access (the top-left pixel fetch). This
     * exact offset is model-specific; 14335 is the usual 48K value.
     */
    private const int FIRST_CONTENDED_TSTATE = 14335;

    public int $borderColour = 7;

    /** EAR input bit (tape / bit 6 of a port 0xFE read). Article 9. */
    public bool $ear = false;

    /** Speaker/MIC bits from the last OUT to 0xFE (beeper lands in Article 8). */
    public int $speaker = 0;

    /** @var list<int> Stall T-states indexed by T-state within the frame. */
    private array $contentionTable;

    public function __construct(private readonly Keyboard $keyboard)
    {
        $this->contentionTable = array_fill(0, self::TSTATES_PER_FRAME, 0);

        // 6,5,4,3,2,1,0,0 repeated across the 128 pixel-fetch cycles of each
        // of the 192 display lines.
        // The last contended T-state (line 191, col 127) is 57246, comfortably
        // inside the 69888-entry table, so no bounds check is needed here.
        $pattern = [6, 5, 4, 3, 2, 1, 0, 0];
        for ($line = 0; $line < self::DISPLAY_LINES; $line++) {
            $lineStart = self::FIRST_CONTENDED_TSTATE + $line * self::CYCLES_PER_LINE;
            for ($col = 0; $col < self::PIXEL_FETCH_CYCLES; $col++) {
                $this->contentionTable[$lineStart + $col] = $pattern[$col & 7];
            }
        }
    }

    /** Stall cycles for a contended-RAM access beginning at this T-state. */
    public function contention(int $tState): int
    {
        if ($tState < 0 || $tState >= self::TSTATES_PER_FRAME) {
            return 0;
        }
        return $this->contentionTable[$tState];
    }

    /**
     * The full per-T-state contention table, for the CPU to read directly.
     *
     * @return list<int>
     */
    public function contentionTable(): array
    {
        return $this->contentionTable;
    }

    /** Read an I/O port. Even ports address the ULA (keyboard + EAR). */
    public function readPort(int $port): int
    {
        if (($port & 0x0001) === 0) {
            // High byte of the port selects which keyboard half-rows to sense.
            $keys = $this->keyboard->sense(($port >> 8) & 0xFF) & 0x1F;
            // Bits 5 and 7 read high; bit 6 is the EAR (tape) input.
            return $keys | 0xA0 | ($this->ear ? 0x40 : 0x00);
        }

        // Unclaimed port. A few games read the "floating bus" here (the byte
        // the ULA is fetching right now) for timing tricks; that refinement can
        // be added later. For now it reads as the idle bus.
        return 0xFF;
    }

    /** Write an I/O port. Even ports set the border colour and sound bits. */
    public function writePort(int $port, int $value): void
    {
        if (($port & 0x0001) === 0) {
            $this->borderColour = $value & 0x07;
            $this->speaker = ($value >> 3) & 0x03; // bit 3 MIC, bit 4 speaker
        }
    }
}
