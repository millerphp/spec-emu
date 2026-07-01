<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Cpu;

use PhpArch\Spectrum\Cpu\Z80;
use PhpArch\Spectrum\Memory\Memory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Z80::class)]
final class Z80Test extends TestCase
{
    private const int ORG = 0x8000;

    private Memory $memory;

    /**
     * Build a CPU with a program assembled into RAM at ORG, PC pointing at it.
     * The Memory is kept on $this->memory so tests can peek at results.
     *
     * @param list<int> $program
     */
    private function cpu(array $program): Z80
    {
        $this->memory = new Memory();
        foreach ($program as $offset => $byte) {
            $this->memory->poke(self::ORG + $offset, $byte);
        }
        $cpu = new Z80($this->memory);
        $cpu->reset();
        $cpu->pc = self::ORG;

        return $cpu;
    }

    // --- Loads -------------------------------------------------------------

    public function testLdImmediateIntoRegister(): void
    {
        $cpu = $this->cpu([0x3E, 0x7F]); // LD A, 0x7F
        $t = $cpu->step();

        self::assertSame(0x7F, $cpu->a);
        self::assertSame(7, $t, 'LD r,n takes 7 T-states');
    }

    public function testLdRegisterToRegister(): void
    {
        $cpu = $this->cpu([0x47]); // LD B, A
        $cpu->a = 0x99;
        $t = $cpu->step();

        self::assertSame(0x99, $cpu->b);
        self::assertSame(4, $t, 'LD r,r takes 4 T-states');
    }

    public function testLdThroughHlWritesMemoryAndCostsTen(): void
    {
        $cpu = $this->cpu([0x36, 0xAB]); // LD (HL), n
        $cpu->setHl(0x9000);
        $t = $cpu->step();

        self::assertSame(0xAB, $this->memory->peek(0x9000));
        self::assertSame(10, $t, 'LD (HL),n takes 10 T-states');
    }

    public function testLdNnA(): void
    {
        $cpu = $this->cpu([0x32, 0x34, 0x90]); // LD (0x9034), A
        $cpu->a = 0x5A;
        $t = $cpu->step();

        self::assertSame(0x5A, $this->memory->peek(0x9034));
        self::assertSame(13, $t);
    }

    public function testLdHlIndirectRoundTrip(): void
    {
        // LD HL,(0x9000) reads a little-endian word placed in memory.
        $cpu = $this->cpu([0x2A, 0x00, 0x90]); // LD HL, (0x9000)
        $this->memory->poke16(0x9000, 0xBEEF);
        $t = $cpu->step();

        self::assertSame(0xBEEF, $cpu->hl());
        self::assertSame(16, $t);
    }

    // --- 8-bit arithmetic flags --------------------------------------------

    public function testAddSetsCarryZeroAndOverflow(): void
    {
        $cpu = $this->cpu([0x87]); // ADD A, A
        $cpu->a = 0x80;
        $cpu->step();

        self::assertSame(0x00, $cpu->a);
        // 0x80+0x80: carry out, result zero, signed overflow (neg+neg->pos).
        self::assertSame(Z80::FLAG_C | Z80::FLAG_Z | Z80::FLAG_PV, $cpu->f);
    }

    public function testAddSetsHalfCarry(): void
    {
        $cpu = $this->cpu([0x80]); // ADD A, B
        $cpu->a = 0x0F;
        $cpu->b = 0x01;
        $cpu->step();

        self::assertSame(0x10, $cpu->a);
        self::assertSame(Z80::FLAG_H, $cpu->f);
    }

    public function testSubToNegativeSetsCarrySignHalfAndN(): void
    {
        $cpu = $this->cpu([0x90]); // SUB B
        $cpu->a = 0x00;
        $cpu->b = 0x01;
        $cpu->step();

        self::assertSame(0xFF, $cpu->a);
        $expected = Z80::FLAG_S | Z80::FLAG_H | Z80::FLAG_N | Z80::FLAG_C
            | Z80::FLAG_F5 | Z80::FLAG_F3;
        self::assertSame($expected, $cpu->f);
    }

    public function testCpDoesNotChangeAccumulatorButSetsZero(): void
    {
        $cpu = $this->cpu([0xB8]); // CP B
        $cpu->a = 0x42;
        $cpu->b = 0x42;
        $cpu->step();

        self::assertSame(0x42, $cpu->a, 'CP must not modify A');
        self::assertSame(Z80::FLAG_Z | Z80::FLAG_N, $cpu->f);
    }

    // --- Logic (parity) ----------------------------------------------------

    public function testAndSetsHalfCarryAndParity(): void
    {
        $cpu = $this->cpu([0xA0]); // AND B
        $cpu->a = 0xF0;
        $cpu->b = 0x0F;
        $cpu->step();

        self::assertSame(0x00, $cpu->a);
        self::assertSame(Z80::FLAG_Z | Z80::FLAG_H | Z80::FLAG_PV, $cpu->f);
    }

    public function testXorClearsAccumulatorWithEvenParity(): void
    {
        $cpu = $this->cpu([0xAF]); // XOR A
        $cpu->a = 0xC3;
        $cpu->step();

        self::assertSame(0x00, $cpu->a);
        self::assertSame(Z80::FLAG_Z | Z80::FLAG_PV, $cpu->f);
    }

    // --- INC / DEC (carry preserved, overflow at the sign boundary) --------

    public function testIncOverflowsAtSevenF(): void
    {
        $cpu = $this->cpu([0x04]); // INC B
        $cpu->b = 0x7F;
        $cpu->f = Z80::FLAG_C;     // carry must survive INC
        $cpu->step();

        self::assertSame(0x80, $cpu->b);
        self::assertSame(Z80::FLAG_S | Z80::FLAG_H | Z80::FLAG_PV | Z80::FLAG_C, $cpu->f);
    }

    public function testDecFromEightyByte(): void
    {
        $cpu = $this->cpu([0x05]); // DEC B
        $cpu->b = 0x80;
        $cpu->f = 0;
        $cpu->step();

        self::assertSame(0x7F, $cpu->b);
        $expected = Z80::FLAG_H | Z80::FLAG_PV | Z80::FLAG_N | Z80::FLAG_F5 | Z80::FLAG_F3;
        self::assertSame($expected, $cpu->f);
    }

    public function testIncHlIndirectCostsElevenTStates(): void
    {
        $cpu = $this->cpu([0x34]); // INC (HL)
        $cpu->setHl(0x9000);
        $this->memory->poke(0x9000, 0x41);
        $t = $cpu->step();

        self::assertSame(0x42, $this->memory->peek(0x9000));
        self::assertSame(11, $t);
    }

    // --- Rotates -----------------------------------------------------------

    public function testRlcaRotatesLeftThroughCarry(): void
    {
        $cpu = $this->cpu([0x07]); // RLCA
        $cpu->a = 0x80;
        $cpu->f = 0;
        $cpu->step();

        self::assertSame(0x01, $cpu->a);
        self::assertSame(Z80::FLAG_C, $cpu->f);
    }

    public function testRraRotatesRightIntoBitSeven(): void
    {
        $cpu = $this->cpu([0x1F]); // RRA
        $cpu->a = 0x00;
        $cpu->f = Z80::FLAG_C;     // incoming carry becomes bit 7
        $cpu->step();

        self::assertSame(0x80, $cpu->a);
        self::assertSame(0, $cpu->f & Z80::FLAG_C, 'old bit 0 (0) becomes carry');
    }

    // --- DAA ---------------------------------------------------------------

    public function testDaaWrapsNineNineToZeroWithCarry(): void
    {
        $cpu = $this->cpu([0x27]); // DAA
        $cpu->a = 0x9A;
        $cpu->f = 0;               // after an addition (N=0)
        $cpu->step();

        self::assertSame(0x00, $cpu->a);
        self::assertSame(Z80::FLAG_C, $cpu->f & Z80::FLAG_C);
        self::assertSame(Z80::FLAG_Z, $cpu->f & Z80::FLAG_Z);
    }

    // --- Register exchanges ------------------------------------------------

    public function testExDeHlSwapsPairs(): void
    {
        $cpu = $this->cpu([0xEB]); // EX DE, HL
        $cpu->setDe(0x1234);
        $cpu->setHl(0xABCD);
        $cpu->step();

        self::assertSame(0xABCD, $cpu->de());
        self::assertSame(0x1234, $cpu->hl());
    }

    // --- Control flow ------------------------------------------------------

    public function testJrRelativeForward(): void
    {
        $cpu = $this->cpu([0x18, 0x05]); // JR +5
        $t = $cpu->step();

        self::assertSame(self::ORG + 2 + 5, $cpu->pc);
        self::assertSame(12, $t, 'taken JR is 12 T-states');
    }

    public function testConditionalJrNotTakenIsCheaper(): void
    {
        $cpu = $this->cpu([0x20, 0x05]); // JR NZ, +5
        $cpu->f = Z80::FLAG_Z;           // Z set -> NZ false -> not taken
        $t = $cpu->step();

        self::assertSame(self::ORG + 2, $cpu->pc, 'falls through');
        self::assertSame(7, $t, 'untaken JR is 7 T-states');
    }

    public function testJpAbsolute(): void
    {
        $cpu = $this->cpu([0xC3, 0x00, 0x90]); // JP 0x9000
        $t = $cpu->step();

        self::assertSame(0x9000, $cpu->pc);
        self::assertSame(10, $t);
    }

    // --- The showcase: a real program running to completion ----------------

    public function testSumOneToTenProgram(): void
    {
        // LD A,0 ; LD B,10 ; loop: ADD A,B ; DJNZ loop ; HALT
        $cpu = $this->cpu([
            0x3E, 0x00,       // 8000: LD A, 0
            0x06, 0x0A,       // 8002: LD B, 10
            0x80,             // 8004: ADD A, B      <- loop
            0x10, 0xFD,       // 8005: DJNZ loop (-3)
            0x76,             // 8007: HALT
        ]);

        $steps = $cpu->runUntilHalt();

        self::assertTrue($cpu->halted);
        self::assertSame(55, $cpu->a, '10+9+...+1 = 55');
        // 2 setup instructions + 10 iterations of (ADD, DJNZ) + 1 HALT.
        self::assertSame(2 + (10 * 2) + 1, $steps);
    }
}
