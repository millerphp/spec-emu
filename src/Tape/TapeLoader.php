<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tape;

use PhpArch\Spectrum\Cpu\Z80;
use PhpArch\Spectrum\Memory\Memory;

/**
 * Instant ("trap") tape loading. Instead of decoding audio pulses in real time,
 * we intercept the ROM's LD-BYTES routine (0x0556) and satisfy it directly.
 *
 * On entry to LD-BYTES the ROM has set up:
 *   A  = expected flag (0x00 header, 0xFF data)
 *   F  = carry set for LOAD, reset for VERIFY
 *   IX = destination address
 *   DE = number of bytes wanted
 * and the call left a return address on the stack. We serve the next tape
 * block: if its flag matches, copy the bytes into memory and return with carry
 * set (success); otherwise return with carry reset (the ROM reports an error).
 *
 * The authentic pulse-level loader (with the loading stripes) is a bonus.
 */
final class TapeLoader
{
    public const int LD_BYTES = 0x0556;

    public function __construct(
        private readonly Z80 $cpu,
        private readonly Memory $memory,
        private readonly TapeDeck $deck,
    ) {}

    public function load(): void
    {
        $expectedFlag = $this->cpu->a;
        $address = $this->cpu->ix;
        $wanted = $this->cpu->de();
        $isLoad = ($this->cpu->f & Z80::FLAG_C) !== 0;

        $block = $this->deck->nextBlock();
        $success = $block !== null && $block->flag === $expectedFlag;

        if ($success && $isLoad) {
            /** @var TapBlock $block  (non-null implied by $success) */
            $count = min($wanted, strlen($block->data));
            for ($i = 0; $i < $count; $i++) {
                $this->memory->poke(($address + $i) & 0xFFFF, ord($block->data[$i]));
            }
            $this->cpu->ix = ($address + $count) & 0xFFFF;
            $this->cpu->setDe(($wanted - $count) & 0xFFFF);
        }

        $this->returnFromCall($success);
    }

    /** Simulate LD-BYTES' RET, setting carry to signal success/failure. */
    private function returnFromCall(bool $success): void
    {
        $sp = $this->cpu->sp;
        $this->cpu->pc = $this->memory->peek($sp) | ($this->memory->peek(($sp + 1) & 0xFFFF) << 8);
        $this->cpu->sp = ($sp + 2) & 0xFFFF;

        if ($success) {
            $this->cpu->f |= Z80::FLAG_C;
        } else {
            $this->cpu->f &= ~Z80::FLAG_C;
        }
    }
}
