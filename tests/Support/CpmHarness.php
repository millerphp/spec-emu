<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Support;

use PhpArch\Spectrum\Cpu\Z80;
use PhpArch\Spectrum\Memory\Memory;

/**
 * A minimal CP/M host for running the classic Z80 conformance test programs
 * (prelim.com, zexdoc.com, zexall.com). Those are CP/M .COM binaries that load
 * at 0x0100 and print via two BDOS calls: function 2 (print the char in E) and
 * function 9 (print the '$'-terminated string at DE). They finish by jumping to
 * 0x0000 (a CP/M warm boot).
 *
 * We don't emulate CP/M — we just trap PC=0x0005 (the BDOS entry) to service
 * those two calls, and PC=0x0000 to stop. Everything else is the real Z80.
 */
final class CpmHarness
{
    public readonly Memory $memory;
    public readonly Z80 $cpu;

    /** Everything the program printed. */
    public string $output = '';

    /** Optional callback invoked with each freshly printed chunk (live output). */
    private mixed $onOutput;

    public function __construct(?callable $onOutput = null)
    {
        $this->memory = new Memory(protectRom: false); // CP/M expects all-RAM
        $this->cpu = new Z80($this->memory);
        $this->onOutput = $onOutput;
    }

    public function load(string $path): void
    {
        $image = file_get_contents($path);
        if ($image === false) {
            throw new \RuntimeException("Cannot read test program: {$path}");
        }

        $this->cpu->reset();
        $this->memory->load(0x0100, $image);

        // CP/M zero page: FBASE (top of usable RAM) at 0x0006, and a JP at the
        // BDOS entry so programs that inspect it see something sane.
        $this->memory->load(0x0005, "\xC3\x00\xF0"); // JP 0xF000
        $this->cpu->pc = 0x0100;
        $this->cpu->sp = 0xF000;
    }

    /**
     * Run until the program warm-boots (returns true) or the instruction
     * budget is exhausted (returns false).
     */
    public function run(int $maxInstructions): bool
    {
        for ($i = 0; $i < $maxInstructions; $i++) {
            $pc = $this->cpu->pc;

            if ($pc === 0x0000) {
                return true;
            }

            if ($pc === 0x0005) {
                $this->bdos();
                // Simulate the RET that the real BDOS routine would perform.
                $sp = $this->cpu->sp;
                $this->cpu->pc = $this->memory->peek($sp) | ($this->memory->peek($sp + 1) << 8);
                $this->cpu->sp = ($sp + 2) & 0xFFFF;
                continue;
            }

            $this->cpu->step();
        }

        return false;
    }

    private function bdos(): void
    {
        $function = $this->cpu->c;

        if ($function === 2) {
            $this->emit(chr($this->cpu->e));
            return;
        }

        if ($function === 9) {
            $addr = $this->cpu->de();
            $text = '';
            while (($char = $this->memory->peek($addr)) !== 0x24) { // '$'
                $text .= chr($char);
                $addr = ($addr + 1) & 0xFFFF;
            }
            $this->emit($text);
        }
    }

    private function emit(string $text): void
    {
        $this->output .= $text;
        if ($this->onOutput !== null) {
            ($this->onOutput)($text);
        }
    }
}
