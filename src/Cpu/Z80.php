<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Cpu;

use PhpArch\Spectrum\Memory\Memory;

/**
 * The Zilog Z80 CPU — complete instruction set.
 *
 * Article 2 built the fetch-decode-execute loop, the flag model and the core
 * unprefixed instructions. Article 3 completes the chip: 16-bit arithmetic,
 * the stack (PUSH/POP), CALL/RET/RST, the CB rotate/shift/bit group, the ED
 * group (block moves, 16-bit ADC/SBC, NEG, IM, RLD/RRD, I/O), and the DD/FD
 * index-register prefixes with their (IX+d)/(IY+d) addressing and the DDCB/
 * FDCB sub-group — including the undocumented instructions.
 *
 * DECODING. We decode the opcode's bit-fields (see z80.info/decoding.htm):
 *
 *     opcode = xx yyy zzz          x = bits 7-6   y = bits 5-3   z = bits 2-0
 *                                  p = y >> 1     q = y & 1
 *
 * TIMING. Each memory/IO access adds its T-states as it happens, so cycle-exact
 * contended-memory timing (Article 4) can hook the access points directly.
 *
 * MEMPTR (WZ). The Z80 has a hidden internal 16-bit register that leaks into
 * the undocumented flag bits of a few instructions (BIT n,(HL), CCF/SCF). We
 * track it as $memptr so the undocumented-flag tests (zexall) can pass.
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

    /** The hidden WZ / MEMPTR register (undocumented-flag accuracy). */
    public int $memptr = 0x0000;

    /** True after a HALT, until an interrupt wakes the CPU. */
    public bool $halted = false;

    /**
     * Set by the ULA (via the machine) when it asserts the 50 Hz interrupt.
     * The CPU accepts it at the next instruction boundary if interrupts are
     * enabled (IFF1) and we are not in the one-instruction shadow after EI.
     */
    public bool $interruptPending = false;

    /** EI enables interrupts only *after* the following instruction. */
    private bool $eiDelay = false;

    /** Total T-states (clock cycles) executed since power-on. */
    public int $tStates = 0;

    /**
     * Optional I/O bus. Until the ULA is wired up there are no devices, so
     * unclaimed input ports read as 0xFF (the idle bus) and writes vanish.
     */
    private mixed $ioReadHandler = null;
    private mixed $ioWriteHandler = null;

    /**
     * ULA memory-contention delays, indexed by frame T-state. Handed to us
     * directly (rather than via a callback) so the hot path is a plain array
     * read, not a closure call. Null means no contention (test harness).
     *
     * @var list<int>|null
     */
    private ?array $contentionTable = null;

    /**
     * Address traps: when PC reaches a key, the handler runs instead of the
     * instruction. Used to intercept ROM routines (e.g. instant tape loading).
     *
     * @var array<int, callable():void>
     */
    private array $traps = [];

    /** @var list<int> */ private array $parity;
    /** @var list<int> */ private array $sz53;
    /** @var list<int> */ private array $sz53p;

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
     * Register I/O port handlers (Articles 4/6). $read receives the 16-bit port
     * and returns a byte; $write receives (port, value).
     *
     * @param callable(int):int       $read
     * @param callable(int,int):void  $write
     */
    public function setIoHandlers(callable $read, callable $write): void
    {
        $this->ioReadHandler = $read;
        $this->ioWriteHandler = $write;
    }

    /**
     * Supply the ULA's per-T-state contention-delay table.
     *
     * @param list<int> $table
     */
    public function setContentionTable(array $table): void
    {
        $this->contentionTable = $table;
    }

    /**
     * Trap a ROM address: when execution reaches it, $handler runs instead of
     * the instruction (it is responsible for advancing PC, e.g. by returning).
     *
     * @param callable():void $handler
     */
    public function setTrap(int $address, callable $handler): void
    {
        $this->traps[$address & 0xFFFF] = $handler;
    }

    public function clearTrap(int $address): void
    {
        unset($this->traps[$address & 0xFFFF]);
    }

    public function reset(): void
    {
        $this->pc = 0x0000;
        $this->i = 0x00;
        $this->r = 0x00;
        $this->iff1 = $this->iff2 = false;
        $this->interruptMode = 0;
        $this->memptr = 0x0000;
        $this->halted = false;
        $this->interruptPending = false;
        $this->eiDelay = false;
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

    public function step(): int
    {
        $start = $this->tStates;

        if ($this->interruptPending && $this->iff1 && !$this->eiDelay) {
            $this->acceptInterrupt();
            return $this->tStates - $start;
        }
        $this->eiDelay = false;

        if ($this->traps !== [] && isset($this->traps[$this->pc])) {
            ($this->traps[$this->pc])();
            return $this->tStates - $start;
        }

        if ($this->halted) {
            $this->tStates += 4;
            $this->incR();
            return $this->tStates - $start;
        }

        $this->decode($this->fetchOpcode());

        return $this->tStates - $start;
    }

    /**
     * Accept a maskable interrupt: disable further interrupts, wake from HALT,
     * push PC and vector according to the interrupt mode. IM 0 and IM 1 both
     * jump to 0x0038 (there is no external device to put an opcode on the bus).
     */
    /** Count of maskable interrupts accepted (diagnostics / tests). */
    public int $interruptsAccepted = 0;

    private function acceptInterrupt(): void
    {
        $this->interruptPending = false;
        $this->interruptsAccepted++;
        $this->halted = false;
        $this->iff1 = $this->iff2 = false;
        $this->incR();
        $this->push16($this->pc);

        if ($this->interruptMode === 2) {
            $this->tStates += 7;
            $this->pc = $this->loadWord(($this->i << 8) | 0xFF);
        } else {
            $this->tStates += 7;
            $this->pc = 0x0038;
        }
        $this->memptr = $this->pc;
    }

    public function runUntilHalt(int $maxSteps = 5_000_000): int
    {
        $steps = 0;
        while (!$this->halted && $steps < $maxSteps) {
            $this->step();
            $steps++;
        }
        return $steps;
    }

    // --- Bus primitives ----------------------------------------------------

    private function fetchOpcode(): int
    {
        $addr = $this->pc;
        $this->contend($addr);
        $opcode = $this->memory->peek($addr);
        $this->pc = ($addr + 1) & 0xFFFF;
        $this->tStates += 4;
        $this->incR();

        return $opcode;
    }

    private function fetchByte(): int
    {
        $addr = $this->pc;
        $this->contend($addr);
        $byte = $this->memory->peek($addr);
        $this->pc = ($addr + 1) & 0xFFFF;
        $this->tStates += 3;

        return $byte;
    }

    private function fetchWord(): int
    {
        return $this->fetchByte() | ($this->fetchByte() << 8);
    }

    private function readByte(int $addr): int
    {
        $this->contend($addr);
        $this->tStates += 3;
        return $this->memory->peek($addr & 0xFFFF);
    }

    private function writeByte(int $addr, int $value): void
    {
        $this->contend($addr);
        $this->tStates += 3;
        $this->memory->poke($addr & 0xFFFF, $value);
    }

    /**
     * Apply ULA memory contention for an access to contended RAM. The 48K
     * Spectrum shares the lower 16 KB (0x4000-0x7FFF) between the CPU and the
     * ULA; while the ULA is drawing, it stalls the CPU for a few T-states.
     */
    private function contend(int $addr): void
    {
        if ($this->contentionTable !== null && ($addr & 0xC000) === 0x4000) {
            $this->tStates += $this->contentionTable[$this->tStates] ?? 0;
        }
    }

    private function readPort(int $port): int
    {
        $this->tStates += 4;
        return $this->ioReadHandler === null ? 0xFF : (($this->ioReadHandler)($port & 0xFFFF) & 0xFF);
    }

    private function writePort(int $port, int $value): void
    {
        $this->tStates += 4;
        if ($this->ioWriteHandler !== null) {
            ($this->ioWriteHandler)($port & 0xFFFF, $value & 0xFF);
        }
    }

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
            6 => $this->readByte($this->hl()),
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
            6 => $this->writeByte($this->hl(), $value),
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

    /** Register pair for PUSH/POP: index 3 is AF, not SP. */
    private function getRp2(int $p): int
    {
        return match ($p) {
            0 => $this->bc(), 1 => $this->de(),
            2 => $this->hl(), 3 => $this->af(),
            default => throw new \LogicException('pair index must be 0-3'),
        };
    }

    private function setRp2(int $p, int $value): void
    {
        $value &= 0xFFFF;
        match ($p) {
            0 => $this->setBc($value), 1 => $this->setDe($value),
            2 => $this->setHl($value), 3 => $this->setAf($value),
            default => throw new \LogicException('pair index must be 0-3'),
        };
    }

    // --- Top-level decoder & prefixes --------------------------------------

    private function decode(int $opcode): void
    {
        match ($opcode) {
            0xCB => $this->decodeCB(),
            0xED => $this->decodeED(),
            0xDD => $this->decodeIndex(false),
            0xFD => $this->decodeIndex(true),
            default => $this->decodeMain($opcode),
        };
    }

    private function decodeMain(int $opcode): void
    {
        $x = $opcode >> 6;
        $y = ($opcode >> 3) & 0x07;
        $z = $opcode & 0x07;
        $p = $y >> 1;
        $q = $y & 0x01;

        switch ($x) {
            case 1:
                if ($y === 6 && $z === 6) {
                    $this->halted = true;
                    return;
                }
                $this->setReg($y, $this->getReg($z));
                return;

            case 2:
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
            case 0:
                match ($y) {
                    0 => null,                               // NOP
                    1 => $this->exAfAf(),                    // EX AF, AF'
                    2 => $this->djnz(),                      // DJNZ d
                    3 => $this->jr(true),                    // JR d
                    default => $this->jr($this->cc($y - 4)), // JR cc, d
                };
                return;

            case 1:
                if ($q === 0) {
                    $this->setRp($p, $this->fetchWord());    // LD rp[p], nn
                } else {
                    $this->addHl($this->getRp($p));          // ADD HL, rp[p]
                }
                return;

            case 2:
                $this->decodeIndirectLoads($p, $q);
                return;

            case 3:
                $this->setRp($p, $this->getRp($p) + ($q === 0 ? 1 : -1)); // INC/DEC rp
                $this->tStates += 2;
                return;

            case 4:
                $this->setReg($y, $this->inc8($this->getReg($y)));       // INC r
                if ($y === 6) { $this->tStates += 1; }
                return;

            case 5:
                $this->setReg($y, $this->dec8($this->getReg($y)));       // DEC r
                if ($y === 6) { $this->tStates += 1; }
                return;

            case 6:
                $this->setReg($y, $this->fetchByte());                   // LD r, n
                return;

            case 7:
                match ($y) {
                    0 => $this->rlca(), 1 => $this->rrca(),
                    2 => $this->rla(),  3 => $this->rra(),
                    4 => $this->daa(),  5 => $this->cpl(),
                    6 => $this->scf(),  7 => $this->ccf(),
                    default => throw new \LogicException('unreachable'),
                };
                return;
        }
    }

    private function decodeIndirectLoads(int $p, int $q): void
    {
        if ($q === 0) {
            match ($p) {
                0 => $this->writeToPointer($this->bc(), $this->a),      // LD (BC), A
                1 => $this->writeToPointer($this->de(), $this->a),      // LD (DE), A
                2 => $this->storeWord($this->fetchWord(), $this->hl()), // LD (nn), HL
                3 => $this->storeAccumulator($this->fetchWord()),       // LD (nn), A
                default => throw new \LogicException('pair index must be 0-3'),
            };
            return;
        }

        match ($p) {
            0 => $this->loadAccumulatorFrom($this->bc()),               // LD A, (BC)
            1 => $this->loadAccumulatorFrom($this->de()),               // LD A, (DE)
            2 => $this->setHl($this->loadWord($this->fetchWord())),     // LD HL, (nn)
            3 => $this->loadAccumulatorFrom($this->fetchWord()),        // LD A, (nn)
            default => throw new \LogicException('pair index must be 0-3'),
        };
    }

    private function decodeX3(int $y, int $z, int $p, int $q): void
    {
        switch ($z) {
            case 0: // RET cc
                $this->tStates += 1;
                if ($this->cc($y)) {
                    $this->pc = $this->pop16();
                    $this->memptr = $this->pc;
                }
                return;

            case 1:
                if ($q === 0) {
                    $this->setRp2($p, $this->pop16());   // POP rp2
                    return;
                }
                match ($p) {
                    0 => $this->ret(),                   // RET
                    1 => $this->exx(),                   // EXX
                    2 => $this->pc = $this->hl(),        // JP (HL)
                    3 => $this->ldSpHl(),                // LD SP, HL
                    default => throw new \LogicException('pair index must be 0-3'),
                };
                return;

            case 2: // JP cc, nn
                $target = $this->fetchWord();
                $this->memptr = $target;
                if ($this->cc($y)) {
                    $this->pc = $target;
                }
                return;

            case 3:
                match ($y) {
                    0 => $this->jp(),                    // JP nn
                    1 => $this->decodeCB(),              // (CB prefix)
                    2 => $this->outNA(),                 // OUT (n), A
                    3 => $this->inNA(),                  // IN A, (n)
                    4 => $this->exSpHl(),                // EX (SP), HL
                    5 => $this->exDeHl(),                // EX DE, HL
                    6 => $this->setInterrupts(false),    // DI
                    7 => $this->setInterrupts(true),     // EI
                    default => throw new \LogicException('unreachable'),
                };
                return;

            case 4: // CALL cc, nn
                $this->callConditional($this->cc($y));
                return;

            case 5:
                if ($q === 0) {
                    $this->push16($this->getRp2($p));    // PUSH rp2
                    $this->tStates += 1;
                    return;
                }
                match ($p) {
                    0 => $this->call(),                  // CALL nn
                    1 => $this->decodeIndex(false),      // (DD prefix)
                    2 => $this->decodeED(),              // (ED prefix)
                    3 => $this->decodeIndex(true),       // (FD prefix)
                    default => throw new \LogicException('pair index must be 0-3'),
                };
                return;

            case 6: // alu[y] A, n
                $this->alu($y, $this->fetchByte());
                return;

            case 7: // RST
                $this->tStates += 1;
                $this->push16($this->pc);
                $this->pc = $y * 8;
                $this->memptr = $this->pc;
                return;
        }
    }

    // --- CB prefix: rotates, shifts, BIT/RES/SET ---------------------------

    private function decodeCB(): void
    {
        $op = $this->fetchOpcode();
        $x = $op >> 6;
        $y = ($op >> 3) & 0x07;
        $z = $op & 0x07;

        if ($z === 6) { // operate on (HL)
            $addr = $this->hl();
            $value = $this->readByte($addr);
            $this->tStates += 1;
            if ($x === 1) {
                $this->bitFlags($y, $value, ($this->memptr >> 8) & 0xFF);
                return;
            }
            $this->writeByte($addr, $this->cbOp($x, $y, $value));
            return;
        }

        $value = $this->getReg($z);
        if ($x === 1) {
            $this->bitFlags($y, $value, $value);
            return;
        }
        $this->setReg($z, $this->cbOp($x, $y, $value));
    }

    private function cbOp(int $x, int $y, int $value): int
    {
        return match ($x) {
            0 => $this->rotateShift($y, $value),
            2 => $value & (0xFF ^ (1 << $y)),   // RES (0xFF ^ bit, not ~bit — JIT-safe)
            3 => $value | (1 << $y),    // SET
            default => throw new \LogicException('unreachable'),
        };
    }

    private function rotateShift(int $op, int $value): int
    {
        switch ($op) {
            case 0: $carry = ($value >> 7) & 1; $result = (($value << 1) | $carry) & 0xFF; break;         // RLC
            case 1: $carry = $value & 1; $result = (($value >> 1) | ($carry << 7)) & 0xFF; break;         // RRC
            case 2: $carry = ($value >> 7) & 1; $result = (($value << 1) | ($this->f & self::FLAG_C ? 1 : 0)) & 0xFF; break; // RL
            case 3: $carry = $value & 1; $result = (($value >> 1) | ($this->f & self::FLAG_C ? 0x80 : 0)) & 0xFF; break;      // RR
            case 4: $carry = ($value >> 7) & 1; $result = ($value << 1) & 0xFF; break;                    // SLA
            case 5: $carry = $value & 1; $result = (($value >> 1) | ($value & 0x80)) & 0xFF; break;       // SRA
            case 6: $carry = ($value >> 7) & 1; $result = (($value << 1) | 1) & 0xFF; break;              // SLL (undoc)
            case 7: $carry = $value & 1; $result = ($value >> 1) & 0xFF; break;                           // SRL
            default: throw new \LogicException('unreachable');
        }
        $this->f = $this->sz53p[$result] | ($carry ? self::FLAG_C : 0);

        return $result;
    }

    private function bitFlags(int $bit, int $value, int $undocumentedSource): void
    {
        $this->f = ($this->f & self::FLAG_C)
            | self::FLAG_H
            | ($undocumentedSource & (self::FLAG_F3 | self::FLAG_F5));

        if (($value & (1 << $bit)) === 0) {
            $this->f |= self::FLAG_Z | self::FLAG_PV;
        }
        if ($bit === 7 && ($value & 0x80)) {
            $this->f |= self::FLAG_S;
        }
    }

    // --- ED prefix ---------------------------------------------------------

    private function decodeED(): void
    {
        $op = $this->fetchOpcode();
        $x = $op >> 6;
        $y = ($op >> 3) & 0x07;
        $z = $op & 0x07;
        $p = $y >> 1;
        $q = $y & 0x01;

        if ($x === 2) {
            if ($z <= 3 && $y >= 4) {
                $this->blockOp($y, $z);
            }
            return; // other x=2 codes are NOP-equivalent
        }

        if ($x !== 1) {
            return; // ED with x=0 or x=3 is undefined -> NOP
        }

        switch ($z) {
            case 0: // IN r[y], (C)
                $value = $this->readPort($this->bc());
                $this->memptr = ($this->bc() + 1) & 0xFFFF;
                if ($y !== 6) {
                    $this->setReg($y, $value);
                }
                $this->f = ($this->f & self::FLAG_C) | $this->sz53p[$value];
                return;

            case 1: // OUT (C), r[y]
                $this->writePort($this->bc(), $y === 6 ? 0 : $this->getReg($y));
                $this->memptr = ($this->bc() + 1) & 0xFFFF;
                return;

            case 2: // SBC/ADC HL, rp
                if ($q === 0) {
                    $this->sbcHl($this->getRp($p));
                } else {
                    $this->adcHl($this->getRp($p));
                }
                $this->tStates += 7;
                return;

            case 3: // LD (nn), rp  /  LD rp, (nn)
                $addr = $this->fetchWord();
                $this->memptr = ($addr + 1) & 0xFFFF;
                if ($q === 0) {
                    $this->storeWord($addr, $this->getRp($p));
                } else {
                    $this->setRp($p, $this->loadWord($addr));
                }
                return;

            case 4: // NEG
                $value = $this->a;
                $this->a = 0;
                $this->sub8($value, 0);
                return;

            case 5: // RETN / RETI
                $this->iff1 = $this->iff2;
                $this->ret();
                return;

            case 6: // IM 0/1/2 (y selects the mode)
                $this->interruptMode = [0, 0, 1, 2, 0, 0, 1, 2][$y];
                return;

            case 7:
                match ($y) {
                    0 => $this->ldIA(),   // LD I, A
                    1 => $this->ldRA(),   // LD R, A
                    2 => $this->ldAIorR($this->i), // LD A, I
                    3 => $this->ldAIorR($this->r), // LD A, R
                    4 => $this->rrd(),    // RRD
                    5 => $this->rld(),    // RLD
                    default => null,      // 6,7 = NOP
                };
                return;
        }
    }

    private function blockOp(int $y, int $z): void
    {
        // y: 4=increment, 5=decrement, 6=inc+repeat, 7=dec+repeat
        $delta = ($y & 0x01) === 0 ? 1 : -1;         // +1 for I/IR, -1 for D/DR
        $repeat = $y >= 6;

        match ($z) {
            0 => $this->blockLoad($delta, $repeat),
            1 => $this->blockCompare($delta, $repeat),
            2 => $this->blockIn($delta, $repeat),
            3 => $this->blockOut($delta, $repeat),
            default => throw new \LogicException('unreachable'),
        };
    }

    private function blockLoad(int $delta, bool $repeat): void
    {
        $value = $this->readByte($this->hl());
        $this->writeByte($this->de(), $value);
        $this->tStates += 2;

        $this->setDe(($this->de() + $delta) & 0xFFFF);
        $this->setHl(($this->hl() + $delta) & 0xFFFF);
        $this->setBc(($this->bc() - 1) & 0xFFFF);

        $n = ($value + $this->a) & 0xFF;
        $this->f = ($this->f & (self::FLAG_S | self::FLAG_Z | self::FLAG_C))
            | ($this->bc() !== 0 ? self::FLAG_PV : 0)
            | ($n & self::FLAG_F3)
            | (($n & 0x02) ? self::FLAG_F5 : 0);

        if ($repeat && $this->bc() !== 0) {
            $this->tStates += 5;
            $this->pc = ($this->pc - 2) & 0xFFFF;
            $this->memptr = ($this->pc + 1) & 0xFFFF;
        }
    }

    private function blockCompare(int $delta, bool $repeat): void
    {
        $value = $this->readByte($this->hl());
        $this->tStates += 5;

        $result = ($this->a - $value) & 0xFF;
        $halfCarry = ((($this->a & 0x0F) - ($value & 0x0F)) & 0x10) !== 0;
        $n = ($result - ($halfCarry ? 1 : 0)) & 0xFF;

        $this->setHl(($this->hl() + $delta) & 0xFFFF);
        $this->setBc(($this->bc() - 1) & 0xFFFF);
        $this->memptr = ($this->memptr + $delta) & 0xFFFF;

        $this->f = ($this->f & self::FLAG_C)
            | self::FLAG_N
            | ($halfCarry ? self::FLAG_H : 0)
            | ($result === 0 ? self::FLAG_Z : 0)
            | ($result & self::FLAG_S)
            | ($this->bc() !== 0 ? self::FLAG_PV : 0)
            | ($n & self::FLAG_F3)
            | (($n & 0x02) ? self::FLAG_F5 : 0);

        if ($repeat && $this->bc() !== 0 && $result !== 0) {
            $this->tStates += 5;
            $this->pc = ($this->pc - 2) & 0xFFFF;
            $this->memptr = ($this->pc + 1) & 0xFFFF;
        }
    }

    private function blockIn(int $delta, bool $repeat): void
    {
        $this->tStates += 1;
        $value = $this->readPort($this->bc());
        $this->writeByte($this->hl(), $value);

        $this->b = ($this->b - 1) & 0xFF;
        $this->setHl(($this->hl() + $delta) & 0xFFFF);

        $this->f = $this->sz53[$this->b] | self::FLAG_N | ($value & 0x80 ? self::FLAG_C : 0);

        if ($repeat && $this->b !== 0) {
            $this->tStates += 5;
            $this->pc = ($this->pc - 2) & 0xFFFF;
        }
    }

    private function blockOut(int $delta, bool $repeat): void
    {
        $this->tStates += 1;
        $value = $this->readByte($this->hl());
        $this->b = ($this->b - 1) & 0xFF;
        $this->writePort($this->bc(), $value);

        $this->setHl(($this->hl() + $delta) & 0xFFFF);

        $this->f = $this->sz53[$this->b] | self::FLAG_N | ($value & 0x80 ? self::FLAG_C : 0);

        if ($repeat && $this->b !== 0) {
            $this->tStates += 5;
            $this->pc = ($this->pc - 2) & 0xFFFF;
        }
    }

    private function ldIA(): void { $this->tStates += 1; $this->i = $this->a; }
    private function ldRA(): void { $this->tStates += 1; $this->r = $this->a; }

    private function ldAIorR(int $value): void
    {
        $this->tStates += 1;
        $this->a = $value & 0xFF;
        $this->f = ($this->f & self::FLAG_C)
            | $this->sz53[$this->a]
            | ($this->iff2 ? self::FLAG_PV : 0);
    }

    private function rrd(): void
    {
        $addr = $this->hl();
        $m = $this->readByte($addr);
        $this->tStates += 4;
        $low = $this->a & 0x0F;
        $this->a = ($this->a & 0xF0) | ($m & 0x0F);
        $this->writeByte($addr, (($m >> 4) | ($low << 4)) & 0xFF);
        $this->f = ($this->f & self::FLAG_C) | $this->sz53p[$this->a];
        $this->memptr = ($addr + 1) & 0xFFFF;
    }

    private function rld(): void
    {
        $addr = $this->hl();
        $m = $this->readByte($addr);
        $this->tStates += 4;
        $low = $this->a & 0x0F;
        $this->a = ($this->a & 0xF0) | (($m >> 4) & 0x0F);
        $this->writeByte($addr, (($m << 4) | $low) & 0xFF);
        $this->f = ($this->f & self::FLAG_C) | $this->sz53p[$this->a];
        $this->memptr = ($addr + 1) & 0xFFFF;
    }

    // --- DD / FD index-register prefixes -----------------------------------

    private function getIndex(bool $useIy): int { return $useIy ? $this->iy : $this->ix; }
    private function setIndex(bool $useIy, int $v): void
    {
        if ($useIy) { $this->iy = $v & 0xFFFF; } else { $this->ix = $v & 0xFFFF; }
    }

    private function decodeIndex(bool $useIy): void
    {
        $op = $this->fetchOpcode();

        if ($op === 0xCB) {
            $this->decodeIndexCB($useIy);
            return;
        }

        $x = $op >> 6;
        $y = ($op >> 3) & 0x07;
        $z = $op & 0x07;
        $p = $y >> 1;
        $q = $y & 0x01;

        // Instructions that actually use the index register; anything else
        // behaves as if the DD/FD prefix were absent.
        switch ($op) {
            case 0x09: case 0x19: case 0x29: case 0x39: // ADD IX, pp
                $pp = match ($p) {
                    0 => $this->bc(), 1 => $this->de(),
                    2 => $this->getIndex($useIy), 3 => $this->sp,
                };
                $this->setIndex($useIy, $this->add16($this->getIndex($useIy), $pp));
                return;

            case 0x21: $this->setIndex($useIy, $this->fetchWord()); return;       // LD IX, nn
            case 0x22: // LD (nn), IX
                $addr = $this->fetchWord();
                $this->memptr = ($addr + 1) & 0xFFFF;
                $this->storeWord($addr, $this->getIndex($useIy));
                return;
            case 0x2A: // LD IX, (nn)
                $addr = $this->fetchWord();
                $this->memptr = ($addr + 1) & 0xFFFF;
                $this->setIndex($useIy, $this->loadWord($addr));
                return;
            case 0x23: $this->setIndex($useIy, $this->getIndex($useIy) + 1); $this->tStates += 2; return; // INC IX
            case 0x2B: $this->setIndex($useIy, $this->getIndex($useIy) - 1); $this->tStates += 2; return; // DEC IX

            case 0x24: $this->setIndexHigh($useIy, $this->inc8($this->indexHigh($useIy))); return; // INC IXH
            case 0x25: $this->setIndexHigh($useIy, $this->dec8($this->indexHigh($useIy))); return; // DEC IXH
            case 0x2C: $this->setIndexLow($useIy, $this->inc8($this->indexLow($useIy))); return;   // INC IXL
            case 0x2D: $this->setIndexLow($useIy, $this->dec8($this->indexLow($useIy))); return;   // DEC IXL
            case 0x26: $this->setIndexHigh($useIy, $this->fetchByte()); return;   // LD IXH, n
            case 0x2E: $this->setIndexLow($useIy, $this->fetchByte()); return;    // LD IXL, n

            case 0x34: // INC (IX+d)
                $addr = $this->indexAddress($useIy);
                $this->tStates += 1;
                $value = $this->readByte($addr);
                $this->tStates += 1;
                $this->writeByte($addr, $this->inc8($value));
                return;
            case 0x35: // DEC (IX+d)
                $addr = $this->indexAddress($useIy);
                $this->tStates += 1;
                $value = $this->readByte($addr);
                $this->tStates += 1;
                $this->writeByte($addr, $this->dec8($value));
                return;
            case 0x36: // LD (IX+d), n
                $addr = $this->indexAddress($useIy, extraInternal: 0);
                $n = $this->fetchByte();
                $this->tStates += 2;
                $this->writeByte($addr, $n);
                return;

            case 0xE1: $this->setIndex($useIy, $this->pop16()); return;           // POP IX
            case 0xE5: $this->push16($this->getIndex($useIy)); $this->tStates += 1; return; // PUSH IX
            case 0xE3: $this->exSpIndex($useIy); return;                          // EX (SP), IX
            case 0xE9: $this->pc = $this->getIndex($useIy); return;               // JP (IX)
            case 0xF9: $this->setIndex($useIy, $this->getIndex($useIy)); $this->sp = $this->getIndex($useIy); $this->tStates += 2; return; // LD SP, IX
        }

        if ($x === 1 && !($y === 6 && $z === 6)) { // LD with index registers
            $this->indexedLd($useIy, $y, $z);
            return;
        }
        if ($x === 2) { // ALU A, (IX+d) / IXH / IXL
            $this->alu($y, $this->indexedOperand($useIy, $z));
            return;
        }

        // Prefix had no index-relevant effect: run the opcode as normal.
        $this->decodeMain($op);
    }

    private function indexHigh(bool $useIy): int { return ($this->getIndex($useIy) >> 8) & 0xFF; }
    private function indexLow(bool $useIy): int { return $this->getIndex($useIy) & 0xFF; }
    private function setIndexHigh(bool $useIy, int $v): void
    {
        $this->setIndex($useIy, (($v & 0xFF) << 8) | ($this->getIndex($useIy) & 0x00FF));
    }
    private function setIndexLow(bool $useIy, int $v): void
    {
        $this->setIndex($useIy, ($this->getIndex($useIy) & 0xFF00) | ($v & 0xFF));
    }

    /** Fetch the displacement and compute (IX+d); adds the address-calc cycles. */
    private function indexAddress(bool $useIy, int $extraInternal = 5): int
    {
        $d = $this->signed8($this->fetchByte());
        $this->tStates += $extraInternal;
        $addr = ($this->getIndex($useIy) + $d) & 0xFFFF;
        $this->memptr = $addr;

        return $addr;
    }

    /** LD in indexed mode. 4/5 map to IXH/IXL unless (IX+d) is involved. */
    private function indexedLd(bool $useIy, int $y, int $z): void
    {
        $memory = $y === 6 || $z === 6;
        $addr = $memory ? $this->indexAddress($useIy) : 0;

        $value = $this->indexReg($useIy, $z, $memory, $addr);
        $this->indexRegSet($useIy, $y, $value, $memory, $addr);
    }

    /** ALU operand in indexed mode. */
    private function indexedOperand(bool $useIy, int $z): int
    {
        if ($z === 6) {
            return $this->readByte($this->indexAddress($useIy));
        }
        return $this->indexReg($useIy, $z, false, 0);
    }

    private function indexReg(bool $useIy, int $i, bool $memory, int $addr): int
    {
        return match ($i) {
            0 => $this->b, 1 => $this->c, 2 => $this->d, 3 => $this->e,
            4 => $memory ? $this->h : $this->indexHigh($useIy),
            5 => $memory ? $this->l : $this->indexLow($useIy),
            6 => $this->readByte($addr),
            7 => $this->a,
            default => throw new \LogicException('register index must be 0-7'),
        };
    }

    private function indexRegSet(bool $useIy, int $i, int $value, bool $memory, int $addr): void
    {
        $value &= 0xFF;
        match ($i) {
            0 => $this->b = $value, 1 => $this->c = $value,
            2 => $this->d = $value, 3 => $this->e = $value,
            4 => $memory ? $this->h = $value : $this->setIndexHigh($useIy, $value),
            5 => $memory ? $this->l = $value : $this->setIndexLow($useIy, $value),
            6 => $this->writeByte($addr, $value),
            7 => $this->a = $value,
            default => throw new \LogicException('register index must be 0-7'),
        };
    }

    private function exSpIndex(bool $useIy): void
    {
        $sp = $this->sp;
        $low = $this->readByte($sp);
        $high = $this->readByte(($sp + 1) & 0xFFFF);
        $this->tStates += 1;
        $index = $this->getIndex($useIy);
        $this->writeByte(($sp + 1) & 0xFFFF, ($index >> 8) & 0xFF);
        $this->writeByte($sp, $index & 0xFF);
        $this->tStates += 2;
        $this->setIndex($useIy, ($high << 8) | $low);
        $this->memptr = ($high << 8) | $low;
    }

    private function decodeIndexCB(bool $useIy): void
    {
        $d = $this->signed8($this->fetchByte());
        $op = $this->fetchByte();
        $addr = ($this->getIndex($useIy) + $d) & 0xFFFF;
        $this->memptr = $addr;
        $this->tStates += 2;

        $x = $op >> 6;
        $y = ($op >> 3) & 0x07;
        $z = $op & 0x07;

        $value = $this->readByte($addr);
        $this->tStates += 1;

        if ($x === 1) { // BIT n, (IX+d)
            $this->bitFlags($y, $value, ($addr >> 8) & 0xFF);
            return;
        }

        $result = $this->cbOp($x, $y, $value);
        $this->writeByte($addr, $result);

        // Undocumented: the result is also copied into r[z] (except (HL)).
        if ($z !== 6) {
            $this->setReg($z, $result);
        }
    }

    // --- 8-bit arithmetic / logic ------------------------------------------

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

        // Overflow: operands share a sign but the result flips it. The classic
        // form is ~(a ^ value) & (a ^ result) & 0x80, but the raw ~ produces a
        // full-width negative (~0 == -1) that the PHP tracing JIT can leak into
        // $f unmasked. (a ^ value) ^ 0x80 has the identical bit 7 and stays in
        // byte range, so it is correct under both the interpreter and the JIT.
        $this->f = $this->sz53[$result]
            | (($total & 0x100) ? self::FLAG_C : 0)
            | (((($a & 0x0F) + ($value & 0x0F) + $carry) & 0x10) ? self::FLAG_H : 0)
            | (((($a ^ $value) ^ 0x80) & ($a ^ $result) & 0x80) ? self::FLAG_PV : 0);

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

    // --- 16-bit arithmetic -------------------------------------------------

    private function addHl(int $value): void
    {
        $this->setHl($this->add16($this->hl(), $value));
        $this->tStates += 7;
    }

    private function add16(int $reg, int $value): int
    {
        $result = $reg + $value;
        $this->memptr = ($reg + 1) & 0xFFFF;

        $this->f = ($this->f & (self::FLAG_S | self::FLAG_Z | self::FLAG_PV))
            | (((($reg & 0x0FFF) + ($value & 0x0FFF)) & 0x1000) ? self::FLAG_H : 0)
            | (($result & 0x10000) ? self::FLAG_C : 0)
            | (($result >> 8) & (self::FLAG_F3 | self::FLAG_F5));

        return $result & 0xFFFF;
    }

    private function adcHl(int $value): void
    {
        $hl = $this->hl();
        $carry = $this->f & self::FLAG_C ? 1 : 0;
        $result = $hl + $value + $carry;
        $res16 = $result & 0xFFFF;
        $this->memptr = ($hl + 1) & 0xFFFF;

        $this->f = (($res16 & 0x8000) ? self::FLAG_S : 0)
            | ($res16 === 0 ? self::FLAG_Z : 0)
            | (($res16 >> 8) & (self::FLAG_F3 | self::FLAG_F5))
            | (((($hl & 0x0FFF) + ($value & 0x0FFF) + $carry) & 0x1000) ? self::FLAG_H : 0)
            | (((($hl ^ $value) ^ 0x8000) & ($hl ^ $res16) & 0x8000) ? self::FLAG_PV : 0) // ^0x8000, not ~ — JIT-safe
            | (($result & 0x10000) ? self::FLAG_C : 0);

        $this->setHl($res16);
    }

    private function sbcHl(int $value): void
    {
        $hl = $this->hl();
        $carry = $this->f & self::FLAG_C ? 1 : 0;
        $result = $hl - $value - $carry;
        $res16 = $result & 0xFFFF;
        $this->memptr = ($hl + 1) & 0xFFFF;

        $this->f = (($res16 & 0x8000) ? self::FLAG_S : 0)
            | ($res16 === 0 ? self::FLAG_Z : 0)
            | (($res16 >> 8) & (self::FLAG_F3 | self::FLAG_F5))
            | (((($hl & 0x0FFF) - ($value & 0x0FFF) - $carry) & 0x1000) ? self::FLAG_H : 0)
            | ((($hl ^ $value) & ($hl ^ $res16) & 0x8000) ? self::FLAG_PV : 0)
            | self::FLAG_N
            | (($result & 0x10000) ? self::FLAG_C : 0);

        $this->setHl($res16);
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

        $this->f = ($this->f & (0xFF ^ (self::FLAG_C | self::FLAG_PV))) | $carry | $this->parity[$this->a];
    }

    private function cpl(): void
    {
        $this->a = $this->a ^ 0xFF; // CPL: complement a byte (^0xFF, not ~ — JIT-safe)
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

    private function jp(): void
    {
        $target = $this->fetchWord();
        $this->memptr = $target;
        $this->pc = $target;
    }

    private function jr(bool $take): void
    {
        $displacement = $this->signed8($this->fetchByte());
        if ($take) {
            $this->tStates += 5;
            $this->pc = ($this->pc + $displacement) & 0xFFFF;
            $this->memptr = $this->pc;
        }
    }

    private function djnz(): void
    {
        $this->tStates += 1;
        $this->b = ($this->b - 1) & 0xFF;
        $displacement = $this->signed8($this->fetchByte());
        if ($this->b !== 0) {
            $this->tStates += 5;
            $this->pc = ($this->pc + $displacement) & 0xFFFF;
            $this->memptr = $this->pc;
        }
    }

    private function call(): void
    {
        $target = $this->fetchWord();
        $this->memptr = $target;
        $this->tStates += 1;
        $this->push16($this->pc);
        $this->pc = $target;
    }

    private function callConditional(bool $take): void
    {
        $target = $this->fetchWord();
        $this->memptr = $target;
        if ($take) {
            $this->tStates += 1;
            $this->push16($this->pc);
            $this->pc = $target;
        }
    }

    private function ret(): void
    {
        $this->pc = $this->pop16();
        $this->memptr = $this->pc;
    }

    private function push16(int $value): void
    {
        $this->sp = ($this->sp - 1) & 0xFFFF;
        $this->writeByte($this->sp, ($value >> 8) & 0xFF);
        $this->sp = ($this->sp - 1) & 0xFFFF;
        $this->writeByte($this->sp, $value & 0xFF);
    }

    private function pop16(): int
    {
        $low = $this->readByte($this->sp);
        $this->sp = ($this->sp + 1) & 0xFFFF;
        $high = $this->readByte($this->sp);
        $this->sp = ($this->sp + 1) & 0xFFFF;

        return $low | ($high << 8);
    }

    private function ldSpHl(): void
    {
        $this->sp = $this->hl();
        $this->tStates += 2;
    }

    private function exSpHl(): void
    {
        $sp = $this->sp;
        $low = $this->readByte($sp);
        $high = $this->readByte(($sp + 1) & 0xFFFF);
        $this->tStates += 1;
        $this->writeByte(($sp + 1) & 0xFFFF, $this->h);
        $this->writeByte($sp, $this->l);
        $this->tStates += 2;
        $this->l = $low;
        $this->h = $high;
        $this->memptr = ($high << 8) | $low;
    }

    // --- I/O (single) ------------------------------------------------------

    private function inNA(): void
    {
        $port = ($this->a << 8) | $this->fetchByte();
        $this->a = $this->readPort($port);
        $this->memptr = ($port + 1) & 0xFFFF;
    }

    private function outNA(): void
    {
        $n = $this->fetchByte();
        $port = ($this->a << 8) | $n;
        $this->writePort($port, $this->a);
        $this->memptr = (($this->a << 8) | (($n + 1) & 0xFF)) & 0xFFFF;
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
        $this->iff1 = $this->iff2 = $enabled;
        if ($enabled) {
            $this->eiDelay = true; // no interrupt until after the next instruction
        }
    }

    // --- Small memory helpers (with MEMPTR side effects) -------------------

    private function loadAccumulatorFrom(int $addr): void
    {
        $this->a = $this->readByte($addr);
        $this->memptr = ($addr + 1) & 0xFFFF;
    }

    private function storeAccumulator(int $addr): void
    {
        $this->writeByte($addr, $this->a);
        // MEMPTR low = addr+1, high = A (a documented quirk of LD (nn),A).
        $this->memptr = ((($addr + 1) & 0xFF) | ($this->a << 8)) & 0xFFFF;
    }

    private function writeToPointer(int $addr, int $value): void
    {
        $this->writeByte($addr, $value);
        $this->memptr = ((($addr + 1) & 0xFF) | ($value << 8)) & 0xFFFF;
    }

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
}
