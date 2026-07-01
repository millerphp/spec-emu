<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Cpu;

use PhpArch\Spectrum\Cpu\Z80;
use PhpArch\Spectrum\Memory\Memory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for the instruction groups added in Article 3: 16-bit
 * arithmetic, the stack, CALL/RET/RST, the CB group, block moves, ED
 * instructions and the DD/FD indexed addressing.
 */
#[CoversClass(Z80::class)]
final class Z80InstructionsTest extends TestCase
{
    private const int ORG = 0x8000;

    private Memory $memory;

    /** @param list<int> $program */
    private function cpu(array $program): Z80
    {
        $this->memory = new Memory();
        foreach ($program as $offset => $byte) {
            $this->memory->poke(self::ORG + $offset, $byte);
        }
        $cpu = new Z80($this->memory);
        $cpu->reset();
        $cpu->pc = self::ORG;
        $cpu->sp = 0x9000; // in RAM

        return $cpu;
    }

    // --- 16-bit arithmetic -------------------------------------------------

    public function testAddHl(): void
    {
        $cpu = $this->cpu([0x19]); // ADD HL, DE
        $cpu->setHl(0x0FFF);
        $cpu->setDe(0x0001);
        $t = $cpu->step();

        self::assertSame(0x1000, $cpu->hl());
        self::assertSame(Z80::FLAG_H, $cpu->f & Z80::FLAG_H, 'carry out of bit 11');
        self::assertSame(11, $t);
    }

    public function testSbcHlSetsZeroAndCarry(): void
    {
        $cpu = $this->cpu([0xED, 0x42]); // SBC HL, BC
        $cpu->setHl(0x1000);
        $cpu->setBc(0x1000);
        $cpu->f = 0; // carry clear
        $cpu->step();

        self::assertSame(0x0000, $cpu->hl());
        self::assertSame(Z80::FLAG_Z | Z80::FLAG_N, $cpu->f & (Z80::FLAG_Z | Z80::FLAG_N | Z80::FLAG_C));
    }

    public function testAdcHlWithCarry(): void
    {
        $cpu = $this->cpu([0xED, 0x4A]); // ADC HL, BC
        $cpu->setHl(0x0001);
        $cpu->setBc(0x0001);
        $cpu->f = Z80::FLAG_C;
        $cpu->step();

        self::assertSame(0x0003, $cpu->hl());
    }

    // --- Stack -------------------------------------------------------------

    public function testPushPopRoundTrip(): void
    {
        $cpu = $this->cpu([0xC5, 0xE1]); // PUSH BC ; POP HL
        $cpu->setBc(0xBEEF);
        $cpu->step(); // PUSH BC
        self::assertSame(0x8FFE, $cpu->sp);
        self::assertSame(0xBEEF, $this->memory->peek16(0x8FFE));

        $cpu->step(); // POP HL
        self::assertSame(0xBEEF, $cpu->hl());
        self::assertSame(0x9000, $cpu->sp);
    }

    public function testPushPopAfPreservesFlags(): void
    {
        $cpu = $this->cpu([0xF5, 0xF1]); // PUSH AF ; POP AF
        $cpu->a = 0x12;
        $cpu->f = 0xC5;
        $cpu->step();
        $cpu->a = 0x00;
        $cpu->f = 0x00;
        $cpu->step();

        self::assertSame(0x12, $cpu->a);
        self::assertSame(0xC5, $cpu->f);
    }

    // --- CALL / RET / RST --------------------------------------------------

    public function testCallAndReturn(): void
    {
        $cpu = $this->cpu([
            0xCD, 0x06, 0x80, // 8000: CALL 0x8006
            0x76,             // 8003: HALT
            0x00, 0x00,       // 8004-5: padding
            0x3E, 0x42,       // 8006: LD A, 0x42
            0xC9,             // 8008: RET
        ]);
        $cpu->runUntilHalt();

        self::assertSame(0x42, $cpu->a);
        // RET lands on the HALT at 0x8003; fetching HALT advances PC to 0x8004.
        self::assertSame(0x8004, $cpu->pc, 'returned to the HALT after CALL');
        self::assertSame(0x9000, $cpu->sp, 'stack balanced');
    }

    public function testRst(): void
    {
        $cpu = $this->cpu([0xD7]); // RST 0x10
        $cpu->step();

        self::assertSame(0x0010, $cpu->pc);
        self::assertSame(0x8FFE, $cpu->sp);
        self::assertSame(0x8001, $this->memory->peek16(0x8FFE), 'return address pushed');
    }

    // --- CB group ----------------------------------------------------------

    public function testRlcThroughCarry(): void
    {
        $cpu = $this->cpu([0xCB, 0x00]); // RLC B
        $cpu->b = 0x80;
        $cpu->step();

        self::assertSame(0x01, $cpu->b);
        self::assertSame(Z80::FLAG_C, $cpu->f);
    }

    public function testSrl(): void
    {
        $cpu = $this->cpu([0xCB, 0x3F]); // SRL A
        $cpu->a = 0x01;
        $cpu->step();

        self::assertSame(0x00, $cpu->a);
        self::assertSame(Z80::FLAG_Z | Z80::FLAG_PV | Z80::FLAG_C, $cpu->f);
    }

    public function testBitSevenSet(): void
    {
        $cpu = $this->cpu([0xCB, 0x7F]); // BIT 7, A
        $cpu->a = 0x80;
        $cpu->f = 0;
        $cpu->step();

        self::assertSame(0x80, $cpu->a, 'BIT does not modify the register');
        self::assertSame(Z80::FLAG_S | Z80::FLAG_H, $cpu->f);
    }

    public function testBitClearSetsZeroAndParity(): void
    {
        $cpu = $this->cpu([0xCB, 0x47]); // BIT 0, A
        $cpu->a = 0xFE; // bit 0 clear
        $cpu->f = 0;
        $cpu->step();

        self::assertSame(Z80::FLAG_Z | Z80::FLAG_PV, $cpu->f & (Z80::FLAG_Z | Z80::FLAG_PV));
    }

    public function testResAndSet(): void
    {
        $cpu = $this->cpu([0xCB, 0xC0, 0xCB, 0x81]); // SET 0,B ; RES 0,C
        $cpu->b = 0x00;
        $cpu->c = 0xFF;
        $cpu->step();
        $cpu->step();

        self::assertSame(0x01, $cpu->b);
        self::assertSame(0xFE, $cpu->c);
    }

    public function testCbOnHlIndirect(): void
    {
        $cpu = $this->cpu([0xCB, 0x16]); // RL (HL)
        $cpu->setHl(0x9000);
        $cpu->f = 0; // carry clear, so nothing rotates into bit 0
        $this->memory->poke(0x9000, 0x40);
        $t = $cpu->step();

        self::assertSame(0x80, $this->memory->peek(0x9000));
        self::assertSame(15, $t, 'RL (HL) is 15 T-states');
    }

    // --- Block operations --------------------------------------------------

    public function testLdirCopiesBlock(): void
    {
        $cpu = $this->cpu([0xED, 0xB0]); // LDIR
        $cpu->setHl(0x9000);
        $cpu->setDe(0x9100);
        $cpu->setBc(0x0003);
        foreach ([0x11, 0x22, 0x33] as $i => $b) {
            $this->memory->poke(0x9000 + $i, $b);
        }

        // Each iteration re-executes; step three times to move three bytes.
        $cpu->step();
        $cpu->step();
        $cpu->step();

        self::assertSame(0x11, $this->memory->peek(0x9100));
        self::assertSame(0x22, $this->memory->peek(0x9101));
        self::assertSame(0x33, $this->memory->peek(0x9102));
        self::assertSame(0x0000, $cpu->bc());
        self::assertSame(0x9003, $cpu->hl());
        self::assertSame(0x9103, $cpu->de());
    }

    // --- ED misc -----------------------------------------------------------

    public function testNeg(): void
    {
        $cpu = $this->cpu([0xED, 0x44]); // NEG
        $cpu->a = 0x01;
        $cpu->step();

        self::assertSame(0xFF, $cpu->a);
        $expected = Z80::FLAG_S | Z80::FLAG_H | Z80::FLAG_N | Z80::FLAG_C
            | Z80::FLAG_F5 | Z80::FLAG_F3;
        self::assertSame($expected, $cpu->f);
    }

    public function testImSetsInterruptMode(): void
    {
        $cpu = $this->cpu([0xED, 0x5E]); // IM 2
        $cpu->step();

        self::assertSame(2, $cpu->interruptMode);
    }

    // --- DD / FD indexed ---------------------------------------------------

    public function testLdIndexedStore(): void
    {
        $cpu = $this->cpu([0xDD, 0x36, 0x02, 0xAB]); // LD (IX+2), 0xAB
        $cpu->ix = 0x9000;
        $t = $cpu->step();

        self::assertSame(0xAB, $this->memory->peek(0x9002));
        self::assertSame(19, $t);
    }

    public function testLdFromIndexed(): void
    {
        $cpu = $this->cpu([0xDD, 0x7E, 0x02]); // LD A, (IX+2)
        $cpu->ix = 0x9000;
        $this->memory->poke(0x9002, 0x5A);
        $t = $cpu->step();

        self::assertSame(0x5A, $cpu->a);
        self::assertSame(19, $t);
    }

    public function testAddAIndexed(): void
    {
        $cpu = $this->cpu([0xFD, 0x86, 0x01]); // ADD A, (IY+1)
        $cpu->iy = 0x9000;
        $cpu->a = 0x05;
        $this->memory->poke(0x9001, 0x10);
        $cpu->step();

        self::assertSame(0x15, $cpu->a);
    }

    public function testIndexedBitViaDdcb(): void
    {
        $cpu = $this->cpu([0xDD, 0xCB, 0x00, 0xC6]); // SET 0, (IX+0)
        $cpu->ix = 0x9000;
        $this->memory->poke(0x9000, 0x00);
        $cpu->step();

        self::assertSame(0x01, $this->memory->peek(0x9000));
    }

    // --- EX (SP), HL -------------------------------------------------------

    public function testExSpHl(): void
    {
        $cpu = $this->cpu([0xE3]); // EX (SP), HL
        $cpu->sp = 0x9000;
        $cpu->setHl(0xABCD);
        $this->memory->poke16(0x9000, 0x1234);
        $t = $cpu->step();

        self::assertSame(0x1234, $cpu->hl());
        self::assertSame(0xABCD, $this->memory->peek16(0x9000));
        self::assertSame(19, $t);
    }
}
