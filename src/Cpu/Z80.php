<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Cpu;

use PhpArch\Spectrum\Memory\Memory;

/**
 * The Zilog Z80 CPU — the heart of the machine, and roughly 90% of the work.
 *
 * This is a deliberate stub. Articles 2 and 3 build it out:
 *   - Article 2: registers, flags, the fetch-decode-execute loop, and
 *     per-access T-state accounting (designed in from the start, because
 *     cycle-exact contended-memory timing depends on knowing *when within an
 *     instruction* each memory/IO access happens).
 *   - Article 3: the full opcode set including the CB/ED/DD/FD/DDCB/FDCB
 *     prefixes and undocumented instructions, verified against the zexall
 *     test ROM.
 *
 * Registers are modelled explicitly rather than in an array: in PHP, typed
 * integer properties are faster to touch than array elements, which matters
 * in a loop that runs ~3.5 million times a second.
 */
final class Z80
{
    // Main register set (8-bit values kept masked to 0x00-0xFF).
    public int $a = 0xFF, $f = 0xFF;
    public int $b = 0xFF, $c = 0xFF;
    public int $d = 0xFF, $e = 0xFF;
    public int $h = 0xFF, $l = 0xFF;

    // Alternate register set (EX AF,AF' and EXX swap these in).
    public int $a_ = 0xFF, $f_ = 0xFF;
    public int $b_ = 0xFF, $c_ = 0xFF;
    public int $d_ = 0xFF, $e_ = 0xFF;
    public int $h_ = 0xFF, $l_ = 0xFF;

    // Index, stack, program counter, interrupt & refresh registers.
    public int $ix = 0xFFFF, $iy = 0xFFFF;
    public int $sp = 0xFFFF, $pc = 0x0000;
    public int $i = 0x00, $r = 0x00;

    // Interrupt state.
    public bool $iff1 = false, $iff2 = false;
    public int $interruptMode = 0;

    /** Total T-states (clock cycles) executed since power-on. */
    public int $tStates = 0;

    public function __construct(private readonly Memory $memory) {}

    /**
     * Reset the CPU to power-on state. On the Z80, reset zeroes PC, I and R,
     * disables interrupts and selects interrupt mode 0.
     */
    public function reset(): void
    {
        $this->pc = 0x0000;
        $this->i = 0x00;
        $this->r = 0x00;
        $this->iff1 = $this->iff2 = false;
        $this->interruptMode = 0;
        $this->tStates = 0;
    }

    /**
     * Execute a single instruction, returning the T-states it consumed.
     * The decode-and-execute half arrives in Article 2; the fetch primitive
     * below is real, so this already advances PC and refreshes R.
     */
    public function step(): int
    {
        $opcode = $this->fetchOpcode();

        throw new \LogicException(
            sprintf('Opcode decoding arrives in Article 2 (fetched 0x%02X at PC).', $opcode)
        );
    }

    /**
     * Fetch the opcode at PC (an "M1" cycle): read the byte, advance PC, and
     * increment the low 7 bits of R while preserving bit 7 — a genuine Z80
     * quirk that some copy-protection schemes actually check.
     */
    private function fetchOpcode(): int
    {
        $opcode = $this->memory->peek($this->pc);
        $this->pc = ($this->pc + 1) & 0xFFFF;
        $this->r = ($this->r & 0x80) | (($this->r + 1) & 0x7F);

        return $opcode;
    }
}
