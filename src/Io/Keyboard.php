<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Io;

/**
 * The Spectrum keyboard: an 8x5 matrix read through port 0xFE, where the
 * high byte of the port address selects which half-row(s) to sense. Each read
 * returns 5 active-low key bits (0 = pressed).
 *
 * Built in Article 6, together with non-blocking terminal input (stty raw +
 * stream_select on STDIN) and a host-key -> Spectrum-key mapping.
 */
final class Keyboard
{
    /**
     * The eight half-rows, each a 5-bit active-low value (1 = released).
     *
     * @var list<int>
     */
    private array $halfRows = [0x1F, 0x1F, 0x1F, 0x1F, 0x1F, 0x1F, 0x1F, 0x1F];

    /**
     * Sense the keyboard for a port 0xFE read. The high byte of the port
     * address (A8-A15) selects which half-rows to read; an active-low bit is
     * cleared for every selected row that has a pressed key. Article 6 fills
     * in the host-input side; the matrix wiring lives here.
     */
    public function sense(int $highAddressByte): int
    {
        $result = 0x1F;
        for ($row = 0; $row < 8; $row++) {
            if (($highAddressByte & (1 << $row)) === 0) {
                $result &= $this->halfRows[$row];
            }
        }

        return $result;
    }
}
