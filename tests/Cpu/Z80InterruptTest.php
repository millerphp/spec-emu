<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Cpu;

use PhpArch\Spectrum\Cpu\Z80;
use PhpArch\Spectrum\Memory\Memory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** Maskable-interrupt handling added in Article 4. */
#[CoversClass(Z80::class)]
final class Z80InterruptTest extends TestCase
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
        $cpu->sp = 0x9000;

        return $cpu;
    }

    public function testMaskableInterruptIm1JumpsTo0038(): void
    {
        $cpu = $this->cpu([0x00]); // NOP (won't run — interrupt fires first)
        $cpu->iff1 = $cpu->iff2 = true;
        $cpu->interruptMode = 1;
        $cpu->interruptPending = true;

        $cpu->step();

        self::assertSame(0x0038, $cpu->pc);
        self::assertSame(0x8FFE, $cpu->sp);
        self::assertSame(self::ORG, $this->memory->peek16(0x8FFE), 'PC was pushed');
        self::assertFalse($cpu->iff1, 'interrupts disabled on accept');
        self::assertSame(1, $cpu->interruptsAccepted);
    }

    public function testInterruptIgnoredWhenDisabled(): void
    {
        $cpu = $this->cpu([0x00]); // NOP
        $cpu->iff1 = false;
        $cpu->interruptPending = true;

        $cpu->step();

        self::assertSame(self::ORG + 1, $cpu->pc, 'NOP ran, interrupt ignored');
        self::assertSame(0, $cpu->interruptsAccepted);
    }

    public function testEiDelaysInterruptByOneInstruction(): void
    {
        $cpu = $this->cpu([0xFB, 0x00]); // EI ; NOP
        $cpu->iff1 = $cpu->iff2 = false;
        $cpu->interruptMode = 1;
        $cpu->interruptPending = true;

        $cpu->step(); // EI — enables interrupts but shadows the next instruction
        self::assertSame(0, $cpu->interruptsAccepted);

        $cpu->step(); // NOP runs; interrupt still not taken
        self::assertSame(0, $cpu->interruptsAccepted);
        self::assertSame(self::ORG + 2, $cpu->pc);

        $cpu->step(); // now the interrupt is accepted
        self::assertSame(1, $cpu->interruptsAccepted);
        self::assertSame(0x0038, $cpu->pc);
    }

    public function testInterruptWakesFromHalt(): void
    {
        $cpu = $this->cpu([0x76]); // HALT
        $cpu->iff1 = $cpu->iff2 = true;
        $cpu->interruptMode = 1;

        $cpu->step(); // executes HALT
        self::assertTrue($cpu->halted);

        $cpu->interruptPending = true;
        $cpu->step(); // interrupt wakes the CPU

        self::assertFalse($cpu->halted);
        self::assertSame(0x0038, $cpu->pc);
        self::assertSame(self::ORG + 1, $this->memory->peek16(0x8FFE), 'returns after HALT');
    }

    public function testInterruptMode2UsesVectorTable(): void
    {
        $cpu = $this->cpu([0x00]);
        $cpu->iff1 = $cpu->iff2 = true;
        $cpu->interruptMode = 2;
        $cpu->i = 0x80;
        $this->memory->poke16(0x80FF, 0x9000); // vector at (I<<8)|0xFF
        $cpu->interruptPending = true;

        $cpu->step();

        self::assertSame(0x9000, $cpu->pc);
    }
}
