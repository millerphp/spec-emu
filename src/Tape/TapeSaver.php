<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tape;

use PhpArch\Spectrum\Cpu\Z80;
use PhpArch\Spectrum\Memory\Memory;

/**
 * Instant tape SAVE: the mirror of TapeLoader. We trap the ROM's SA-BYTES
 * routine (0x04C2) and, instead of writing audio pulses, grab the block being
 * saved straight from memory and hand it to a TapeRecorder.
 *
 * On entry SA-BYTES has A = flag, IX = start address, DE = number of data
 * bytes, and a return address on the stack — just like LD-BYTES.
 */
final class TapeSaver
{
    public const int SA_BYTES = 0x04C2;

    public function __construct(
        private readonly Z80 $cpu,
        private readonly Memory $memory,
        private readonly TapeRecorder $recorder,
    ) {}

    public function save(): void
    {
        $flag = $this->cpu->a;
        $address = $this->cpu->ix;
        $length = $this->cpu->de();

        $data = '';
        for ($i = 0; $i < $length; $i++) {
            $data .= chr($this->memory->peek(($address + $i) & 0xFFFF));
        }
        $this->recorder->record($flag, $data);

        // Return to the caller with carry set (success), like SA-BYTES does.
        $sp = $this->cpu->sp;
        $this->cpu->pc = $this->memory->peek($sp) | ($this->memory->peek(($sp + 1) & 0xFFFF) << 8);
        $this->cpu->sp = ($sp + 2) & 0xFFFF;
        $this->cpu->f |= Z80::FLAG_C;
    }
}
