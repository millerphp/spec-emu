<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Debug;

use PhpArch\Spectrum\Cpu\Z80;
use PhpArch\Spectrum\Memory\Memory;

/**
 * A small debugger: it formats the CPU state next to the disassembled
 * instruction about to run, and can trace execution line by line. Handy for
 * watching a program (or the ROM) work, and the natural home for the
 * disassembler.
 */
final class Debugger
{
    public function __construct(
        private readonly Z80 $cpu,
        private readonly Memory $memory,
        private readonly Disassembler $disassembler = new Disassembler(),
    ) {}

    /** A one-line view: PC, the instruction bytes, its mnemonic, and registers. */
    public function stateLine(): string
    {
        [$mnemonic, $length] = $this->disassembler->disassemble($this->memory, $this->cpu->pc);

        $bytes = '';
        for ($i = 0; $i < $length; $i++) {
            $bytes .= sprintf('%02X ', $this->memory->peek(($this->cpu->pc + $i) & 0xFFFF));
        }

        return sprintf(
            '%04X  %-9s %-14s AF=%04X BC=%04X DE=%04X HL=%04X IX=%04X IY=%04X SP=%04X  %s',
            $this->cpu->pc,
            rtrim($bytes),
            $mnemonic,
            $this->cpu->af(),
            $this->cpu->bc(),
            $this->cpu->de(),
            $this->cpu->hl(),
            $this->cpu->ix,
            $this->cpu->iy,
            $this->cpu->sp,
            $this->flags(),
        );
    }

    /**
     * Trace up to $maxSteps instructions, one state line each, stopping early
     * on HALT.
     */
    public function trace(int $maxSteps): string
    {
        $out = '';
        for ($i = 0; $i < $maxSteps; $i++) {
            $out .= $this->stateLine() . "\n";
            if ($this->cpu->halted) {
                break;
            }
            $this->cpu->step();
        }

        return $out;
    }

    private function flags(): string
    {
        $names = ['S' => 0x80, 'Z' => 0x40, '5' => 0x20, 'H' => 0x10, '3' => 0x08, 'P' => 0x04, 'N' => 0x02, 'C' => 0x01];
        $out = '';
        foreach ($names as $label => $mask) {
            $out .= ($this->cpu->f & $mask) ? $label : '.';
        }

        return $out;
    }
}
