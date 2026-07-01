<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Cpu;

use PhpArch\Spectrum\Memory\Memory;

/**
 * The Zilog Z80 CPU.
 *
 * Article 2 brings the core to life: the fetch-decode-execute loop, the full
 * register/flag model, and a substantial slice of the instruction set — the
 * 8-bit load group, the 8-bit arithmetic/logic group, 8-bit INC/DEC, the
 * accumulator rotates and adjust ops (DAA/CPL/SCF/CCF), relative and absolute
 * jumps, and the register-exchange ops. That is enough to run real programs.
 *
 * Article 3 completes it — 16-bit arithmetic, PUSH/POP, CALL/RET/RST, the
 * CB/ED/DD/FD prefixes and undocumented behaviour — and proves it against the
 * zexall test ROM.
 *
 * DECODING. Rather than a 256-way table we decode the opcode's bit-fields, the
 * classic scheme (see http://www.z80.info/decoding.htm):
 *
 *     opcode = xx yyy zzz          x = bits 7-6   y = bits 5-3   z = bits 2-0
 *                                  p = y >> 1     q = y & 1
 *
 * Whole families collapse to one arm: x=1 is "LD r[y], r[z]" for every
 * register pair, x=2 is "alu[y] on r[z]", and so on. It is compact and it maps
 * one-to-one onto how the article explains the instruction set.
 *
 * TIMING. Every memory access costs T-states at the moment it happens
 * (opcode fetch = 4, byte read/write = 3, plus per-instruction internal
 * cycles), rather than a single lump sum per instruction. That is deliberate:
 * cycle-exact contended-memory timing (Article 4) needs to know *when* within
 * an instruction each access falls, and this structure already exposes that.
 */
final class Z80
{
    // Flag bit masks within F.
    public const int FLAG_C  = 0x01; // carry
    public const int FLAG_N  = 0x02; // add/subtract
    public const int FLAG_PV = 0x04; // parity / overflow
    public const int FLAG_F3 = 0x08; // undocumented, copy of bit 3
    public const int FLAG_H  = 0x10; // half-carry
    public const int FLAG_F5 = 0x20; // undocumented, copy of bit 5
    public const int FLAG_Z  = 0x40; // zero
    public const int FLAG_S  = 0x80; // sign

    // Main register set (8-bit, kept masked to 0x00-0xFF).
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

    /** True after a HALT, until an interrupt wakes the CPU (Article 4). */
    public bool $halted = false;

    /** Total T-states (clock cycles) executed since power-on. */
    public int $tStates = 0;

    /**
     * Precomputed flag tables, indexed by an 8-bit value:
     *   $parity[v] -> FLAG_PV if v has even parity, else 0
     *   $sz53[v]   -> S, Z, F5 and F3 flags for v
     *   $sz53p[v]  -> $sz53[v] | $parity[v]  (used by the logic ops)
     *
     * @var list<int>
     */
    private array $parity;
    /** @var list<int> */
    private array $sz53;
    /** @var list<int> */
    private array $sz53p;

    public function __construct(private readonly Memory $memory)
    {
        $this->parity = [];
        $this->sz53   = [];
        $this->sz53p  = [];

        for ($v = 0; $v < 256; $v++) {
            $bits = 0;
            for ($b = $v; $b !== 0; $b >>= 1) {
                $bits += $b & 1;
            }
            $parity = ($bits & 1) === 0 ? self::FLAG_PV : 0;

            $sz53 = $v & (self::FLAG_S | self::FLAG_F5 | self::FLAG_F3);
            if ($v === 0) {
                $sz53 |= self::FLAG_Z;
            }

            $this->parity[$v] = $parity;
            $this->sz53[$v]   = $sz53;
            $this->sz53p[$v]  = $sz53 | $parity;
        }
    }

    /**
     * Reset to power-on state: PC, I and R zeroed, interrupts disabled,
     * interrupt mode 0. (RAM and the other registers are not defined by a
     * reset on real hardware; the ROM sets them up.)
     */
    public function reset(): void
    {
        $this->pc = 0x0000;
        $this->i = 0x00;
        $this->r = 0x00;
        $this->iff1 = $this->iff2 = false;
        $this->interruptMode = 0;
        $this->halted = false;
        $this->tStates = 0;
    }

    // --- 16-bit register-pair accessors ------------------------------------

    public function af(): int { return ($this->a << 8) | $this->f; }
    public function bc(): int { return ($this->b << 8) | $this->c; }
    public function de(): int { return ($this->d << 8) | $this->e; }
    public function hl(): int { return ($this->h << 8) | $this->l; }

    public function setAf(int $v): void { $this->a = ($v >> 8) & 0xFF; $this->f = $v & 0xFF; }
    public function setBc(int $v): void { $this->b = ($v >> 8) & 0xFF; $this->c = $v & 0xFF; }
    public function setDe(int $v): void { $this->d = ($v >> 8) & 0xFF; $this->e = $v & 0xFF; }
    public function setHl(int $v): void { $this->h = ($v >> 8) & 0xFF; $this->l = $v & 0xFF; }

    // --- The execution loop ------------------------------------------------

    /** Execute one instruction; return the number of T-states it consumed. */
    public function step(): int
    {
        $start = $this->tStates;

        if ($this->halted) {
            // A halted CPU executes NOPs (still refreshing R) until an
            // interrupt clears the flag. Interrupts arrive in Article 4.
            $this->tStates += 4;
            $this->incR();
            return $this->tStates - $start;
        }

        $this->decode($this->fetchOpcode());

        return $this->tStates - $start;
    }

    /** Run until a HALT (or the safety step limit); return the step count. */
    public function runUntilHalt(int $maxSteps = 5_000_000): int
    {
        $steps = 0;
        while (!$this->halted && $steps < $maxSteps) {
            $this->step();
            $steps++;
        }
        return $steps;
    }

    // --- Bus primitives (each one accounts for its own T-states) -----------

    /** Opcode fetch ("M1"): 4 T-states, advances PC, refreshes R. */
    private function fetchOpcode(): int
    {
        $opcode = $this->memory->peek($this->pc);
        $this->pc = ($this->pc + 1) & 0xFFFF;
        $this->tStates += 4;
        $this->incR();

        return $opcode;
    }

    /** Read the operand byte at PC (3 T-states, advances PC, no R refresh). */
    private function fetchByte(): int
    {
        $byte = $this->memory->peek($this->pc);
        $this->pc = ($this->pc + 1) & 0xFFFF;
        $this->tStates += 3;

        return $byte;
    }

    /** Read a little-endian operand word at PC (6 T-states). */
    private function fetchWord(): int
    {
        return $this->fetchByte() | ($this->fetchByte() << 8);
    }

    private function readByte(int $addr): int
    {
        $this->tStates += 3;
        return $this->memory->peek($addr);
    }

    private function writeByte(int $addr, int $value): void
    {
        $this->tStates += 3;
        $this->memory->poke($addr, $value);
    }

    /** Increment R, preserving bit 7 — a genuine Z80 quirk some code checks. */
    private function incR(): void
    {
        $this->r = ($this->r & 0x80) | (($this->r + 1) & 0x7F);
    }

    // --- Register-file helpers (index 0-7 = B,C,D,E,H,L,(HL),A) ------------

    private function getReg(int $i): int
    {
        return match ($i) {
            0 => $this->b, 1 => $this->c,
            2 => $this->d, 3 => $this->e,
            4 => $this->h, 5 => $this->l,
            6 => $this->readByte($this->hl()), // (HL): a memory access
            7 => $this->a,
            default => throw new \LogicException('register index must be 0-7'),
        };
    }

    private function setReg(int $i, int $value): void
    {
        $value &= 0xFF;
        match ($i) {
            0 => $this->b = $value, 1 => $this->c = $value,
            2 => $this->d = $value, 3 => $this->e = $value,
            4 => $this->h = $value, 5 => $this->l = $value,
            6 => $this->writeByte($this->hl(), $value), // (HL)
            7 => $this->a = $value,
            default => throw new \LogicException('register index must be 0-7'),
        };
    }

    private function getRp(int $p): int
    {
        return match ($p) {
            0 => $this->bc(), 1 => $this->de(),
            2 => $this->hl(), 3 => $this->sp,
            default => throw new \LogicException('pair index must be 0-3'),
        };
    }

    private function setRp(int $p, int $value): void
    {
        $value &= 0xFFFF;
        match ($p) {
            0 => $this->setBc($value), 1 => $this->setDe($value),
            2 => $this->setHl($value), 3 => $this->sp = $value,
            default => throw new \LogicException('pair index must be 0-3'),
        };
    }

    // --- The decoder -------------------------------------------------------

    private function decode(int $opcode): void
    {
        $x = $opcode >> 6;
        $y = ($opcode >> 3) & 0x07;
        $z = $opcode & 0x07;
        $p = $y >> 1;
        $q = $y & 0x01;

        switch ($x) {
            case 1: // LD r[y], r[z]  — with (HL)/(HL) reused as HALT
                if ($y === 6 && $z === 6) {
                    $this->halted = true;
                    return;
                }
                $this->setReg($y, $this->getReg($z));
                return;

            case 2: // alu[y] A, r[z]
                $this->alu($y, $this->getReg($z));
                return;

            case 0:
                $this->decodeX0($y, $z, $p, $q);
                return;

            case 3:
                $this->decodeX3($y, $z, $p, $q);
                return;
        }
    }

    private function decodeX0(int $y, int $z, int $p, int $q): void
    {
        switch ($z) {
            case 0: // relative jumps and the odd ones out
                match ($y) {
                    0 => null,                               // NOP
                    1 => $this->exAfAf(),                    // EX AF, AF'
                    2 => $this->djnz(),                      // DJNZ d
                    3 => $this->jr(true),                    // JR d
                    default => $this->jr($this->cc($y - 4)), // JR cc, d
                };
                return;

            case 1:
                if ($q === 0) {                              // LD rp[p], nn
                    $this->setRp($p, $this->fetchWord());
                    return;
                }
                $this->unimplemented(0x09 | ($p << 4));      // ADD HL, rp — Article 3

            case 2:
                $this->decodeIndirectLoads($p, $q);
                return;

            case 3: // INC/DEC rp[p]  (16-bit, flags untouched)
                $this->setRp($p, $this->getRp($p) + ($q === 0 ? 1 : -1));
                $this->tStates += 2;                         // two internal cycles
                return;

            case 4: // INC r[y]
                $this->setReg($y, $this->inc8($this->getReg($y)));
                if ($y === 6) { $this->tStates += 1; }       // INC (HL) internal cycle
                return;

            case 5: // DEC r[y]
                $this->setReg($y, $this->dec8($this->getReg($y)));
                if ($y === 6) { $this->tStates += 1; }
                return;

            case 6: // LD r[y], n
                $this->setReg($y, $this->fetchByte());
                return;

            case 7: // accumulator ops: RLCA RRCA RLA RRA DAA CPL SCF CCF
                match ($y) {
                    0 => $this->rlca(),
                    1 => $this->rrca(),
                    2 => $this->rla(),
                    3 => $this->rra(),
                    4 => $this->daa(),
                    5 => $this->cpl(),
                    6 => $this->scf(),
                    7 => $this->ccf(),
                    default => throw new \LogicException('unreachable'),
                };
                return;
        }
    }

    private function decodeIndirectLoads(int $p, int $q): void
    {
        if ($q === 0) {
            match ($p) {
                0 => $this->writeByte($this->bc(), $this->a),           // LD (BC), A
                1 => $this->writeByte($this->de(), $this->a),           // LD (DE), A
                2 => $this->storeWord($this->fetchWord(), $this->hl()), // LD (nn), HL
                3 => $this->writeByte($this->fetchWord(), $this->a),    // LD (nn), A
                default => throw new \LogicException('pair index must be 0-3'),
            };
            return;
        }

        match ($p) {
            0 => $this->a = $this->readByte($this->bc()),               // LD A, (BC)
            1 => $this->a = $this->readByte($this->de()),               // LD A, (DE)
            2 => $this->setHl($this->loadWord($this->fetchWord())),     // LD HL, (nn)
            3 => $this->a = $this->readByte($this->fetchWord()),        // LD A, (nn)
            default => throw new \LogicException('pair index must be 0-3'),
        };
    }

    private function decodeX3(int $y, int $z, int $p, int $q): void
    {
        switch ($z) {
            case 1: // EXX lives here (0xD9); POP/RET/JP(HL)/LD SP,HL are Article 3
                if ($q === 1 && $p === 1) {
                    $this->exx();
                    return;
                }
                break;

            case 2: // JP cc[y], nn
                $target = $this->fetchWord();
                if ($this->cc($y)) {
                    $this->pc = $target;
                }
                return;

            case 3:
                match ($y) {
                    0 => $this->pc = $this->fetchWord(), // JP nn
                    5 => $this->exDeHl(),                // EX DE, HL
                    6 => $this->setInterrupts(false),    // DI
                    7 => $this->setInterrupts(true),     // EI
                    default => $this->unimplemented(0xC3 | ($y << 3)),
                };
                return;

            case 6: // alu[y] A, n
                $this->alu($y, $this->fetchByte());
                return;
        }

        // RET cc / POP / PUSH / CALL / RST and the CB/ED/DD/FD prefixes.
        $this->unimplemented(0xC0 | ($y << 3) | $z);
    }

    // --- 8-bit arithmetic / logic (the flag-critical heart of Article 2) ---

    private function alu(int $op, int $value): void
    {
        match ($op) {
            0 => $this->add8($value, 0),
            1 => $this->add8($value, ($this->f & self::FLAG_C) ? 1 : 0),
            2 => $this->sub8($value, 0),
            3 => $this->sub8($value, ($this->f & self::FLAG_C) ? 1 : 0),
            4 => $this->and8($value),
            5 => $this->xor8($value),
            6 => $this->or8($value),
            7 => $this->cp8($value),
            default => throw new \LogicException('alu op must be 0-7'),
        };
    }

    private function add8(int $value, int $carry): void
    {
        $a = $this->a;
        $total = $a + $value + $carry;
        $result = $total & 0xFF;

        $this->f = $this->sz53[$result]
            | (($total & 0x100) ? self::FLAG_C : 0)
            | (((($a & 0x0F) + ($value & 0x0F) + $carry) & 0x10) ? self::FLAG_H : 0)
            | ((~($a ^ $value) & ($a ^ $result) & 0x80) ? self::FLAG_PV : 0);
        // FLAG_N stays 0 — this was an addition.

        $this->a = $result;
    }

    private function sub8(int $value, int $carry): void
    {
        $a = $this->a;
        $total = $a - $value - $carry;
        $result = $total & 0xFF;

        $this->f = $this->sz53[$result]
            | self::FLAG_N
            | (($total & 0x100) ? self::FLAG_C : 0)
            | (((($a & 0x0F) - ($value & 0x0F) - $carry) & 0x10) ? self::FLAG_H : 0)
            | ((($a ^ $value) & ($a ^ $result) & 0x80) ? self::FLAG_PV : 0);

        $this->a = $result;
    }

    private function and8(int $value): void
    {
        $this->a &= $value;
        $this->f = $this->sz53p[$this->a] | self::FLAG_H;
    }

    private function or8(int $value): void
    {
        $this->a |= $value;
        $this->f = $this->sz53p[$this->a];
    }

    private function xor8(int $value): void
    {
        $this->a ^= $value;
        $this->f = $this->sz53p[$this->a];
    }

    /** CP: like SUB but A is unchanged, and F3/F5 come from the operand. */
    private function cp8(int $value): void
    {
        $a = $this->a;
        $total = $a - $value;
        $result = $total & 0xFF;

        $this->f = ($result & self::FLAG_S)
            | (($result === 0) ? self::FLAG_Z : 0)
            | ($value & (self::FLAG_F3 | self::FLAG_F5))
            | self::FLAG_N
            | (($total & 0x100) ? self::FLAG_C : 0)
            | (((($a & 0x0F) - ($value & 0x0F)) & 0x10) ? self::FLAG_H : 0)
            | ((($a ^ $value) & ($a ^ $result) & 0x80) ? self::FLAG_PV : 0);
    }

    /** INC leaves the carry flag untouched (unlike ADD). */
    private function inc8(int $value): int
    {
        $result = ($value + 1) & 0xFF;
        $this->f = ($this->f & self::FLAG_C)
            | $this->sz53[$result]
            | ((($value & 0x0F) === 0x0F) ? self::FLAG_H : 0)
            | (($result === 0x80) ? self::FLAG_PV : 0);

        return $result;
    }

    private function dec8(int $value): int
    {
        $result = ($value - 1) & 0xFF;
        $this->f = ($this->f & self::FLAG_C)
            | self::FLAG_N
            | $this->sz53[$result]
            | ((($value & 0x0F) === 0x00) ? self::FLAG_H : 0)
            | (($result === 0x7F) ? self::FLAG_PV : 0);

        return $result;
    }

    // --- Accumulator rotates and adjusts -----------------------------------

    private function rlca(): void
    {
        $carry = ($this->a >> 7) & 1;
        $this->a = (($this->a << 1) | $carry) & 0xFF;
        $this->f = ($this->f & (self::FLAG_S | self::FLAG_Z | self::FLAG_PV))
            | ($this->a & (self::FLAG_F3 | self::FLAG_F5))
            | ($carry ? self::FLAG_C : 0);
    }

    private function rrca(): void
    {
        $carry = $this->a & 1;
        $this->a = (($this->a >> 1) | ($carry << 7)) & 0xFF;
        $this->f = ($this->f & (self::FLAG_S | self::FLAG_Z | self::FLAG_PV))
            | ($this->a & (self::FLAG_F3 | self::FLAG_F5))
            | ($carry ? self::FLAG_C : 0);
    }

    private function rla(): void
    {
        $carry = ($this->a >> 7) & 1;
        $this->a = (($this->a << 1) | (($this->f & self::FLAG_C) ? 1 : 0)) & 0xFF;
        $this->f = ($this->f & (self::FLAG_S | self::FLAG_Z | self::FLAG_PV))
            | ($this->a & (self::FLAG_F3 | self::FLAG_F5))
            | ($carry ? self::FLAG_C : 0);
    }

    private function rra(): void
    {
        $carry = $this->a & 1;
        $this->a = (($this->a >> 1) | (($this->f & self::FLAG_C) ? 0x80 : 0)) & 0xFF;
        $this->f = ($this->f & (self::FLAG_S | self::FLAG_Z | self::FLAG_PV))
            | ($this->a & (self::FLAG_F3 | self::FLAG_F5))
            | ($carry ? self::FLAG_C : 0);
    }

    /** Decimal adjust after add/subtract — corrects A to packed BCD. */
    private function daa(): void
    {
        $add = 0;
        $carry = $this->f & self::FLAG_C;

        if (($this->f & self::FLAG_H) || ($this->a & 0x0F) > 9) {
            $add |= 0x06;
        }
        if ($carry || $this->a > 0x99) {
            $add |= 0x60;
        }
        if ($this->a > 0x99) {
            $carry = self::FLAG_C;
        }

        if ($this->f & self::FLAG_N) {
            $this->sub8($add, 0);
        } else {
            $this->add8($add, 0);
        }

        // SUB/ADD set carry and overflow; DAA wants the BCD carry and parity.
        $this->f = ($this->f & ~(self::FLAG_C | self::FLAG_PV)) | $carry | $this->parity[$this->a];
    }

    private function cpl(): void
    {
        $this->a = (~$this->a) & 0xFF;
        $this->f = ($this->f & (self::FLAG_S | self::FLAG_Z | self::FLAG_PV | self::FLAG_C))
            | self::FLAG_H | self::FLAG_N
            | ($this->a & (self::FLAG_F3 | self::FLAG_F5));
    }

    private function scf(): void
    {
        $this->f = ($this->f & (self::FLAG_S | self::FLAG_Z | self::FLAG_PV))
            | ($this->a & (self::FLAG_F3 | self::FLAG_F5))
            | self::FLAG_C;
    }

    private function ccf(): void
    {
        $oldCarry = $this->f & self::FLAG_C;
        $this->f = ($this->f & (self::FLAG_S | self::FLAG_Z | self::FLAG_PV))
            | ($oldCarry ? self::FLAG_H : 0)
            | ($oldCarry ? 0 : self::FLAG_C)
            | ($this->a & (self::FLAG_F3 | self::FLAG_F5));
    }

    // --- Control flow ------------------------------------------------------

    /** Evaluate condition code i (NZ,Z,NC,C,PO,PE,P,M). */
    private function cc(int $i): bool
    {
        return match ($i) {
            0 => ($this->f & self::FLAG_Z) === 0,
            1 => ($this->f & self::FLAG_Z) !== 0,
            2 => ($this->f & self::FLAG_C) === 0,
            3 => ($this->f & self::FLAG_C) !== 0,
            4 => ($this->f & self::FLAG_PV) === 0,
            5 => ($this->f & self::FLAG_PV) !== 0,
            6 => ($this->f & self::FLAG_S) === 0,
            7 => ($this->f & self::FLAG_S) !== 0,
            default => throw new \LogicException('condition code must be 0-7'),
        };
    }

    private function jr(bool $take): void
    {
        $displacement = $this->signed8($this->fetchByte());
        if ($take) {
            $this->tStates += 5; // internal cycles only when the branch is taken
            $this->pc = ($this->pc + $displacement) & 0xFFFF;
        }
    }

    private function djnz(): void
    {
        $this->tStates += 1; // the extra M1 cycle DJNZ carries
        $this->b = ($this->b - 1) & 0xFF;
        $displacement = $this->signed8($this->fetchByte());
        if ($this->b !== 0) {
            $this->tStates += 5;
            $this->pc = ($this->pc + $displacement) & 0xFFFF;
        }
    }

    // --- Exchanges & interrupt enable --------------------------------------

    private function exAfAf(): void
    {
        [$this->a, $this->a_] = [$this->a_, $this->a];
        [$this->f, $this->f_] = [$this->f_, $this->f];
    }

    private function exx(): void
    {
        [$this->b, $this->b_] = [$this->b_, $this->b];
        [$this->c, $this->c_] = [$this->c_, $this->c];
        [$this->d, $this->d_] = [$this->d_, $this->d];
        [$this->e, $this->e_] = [$this->e_, $this->e];
        [$this->h, $this->h_] = [$this->h_, $this->h];
        [$this->l, $this->l_] = [$this->l_, $this->l];
    }

    private function exDeHl(): void
    {
        [$this->d, $this->h] = [$this->h, $this->d];
        [$this->e, $this->l] = [$this->l, $this->e];
    }

    private function setInterrupts(bool $enabled): void
    {
        // Note: EI actually only takes effect after the *following* instruction.
        // That one-instruction delay is added when interrupts arrive (Article 4).
        $this->iff1 = $this->iff2 = $enabled;
    }

    // --- Small helpers -----------------------------------------------------

    private function storeWord(int $addr, int $value): void
    {
        $this->writeByte($addr, $value & 0xFF);
        $this->writeByte(($addr + 1) & 0xFFFF, ($value >> 8) & 0xFF);
    }

    private function loadWord(int $addr): int
    {
        return $this->readByte($addr) | ($this->readByte(($addr + 1) & 0xFFFF) << 8);
    }

    private function signed8(int $byte): int
    {
        return $byte < 0x80 ? $byte : $byte - 0x100;
    }

    private function unimplemented(int $opcode): never
    {
        throw new \LogicException(
            sprintf('Opcode 0x%02X is implemented in Article 3.', $opcode & 0xFF)
        );
    }
}
