<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Memory;

use PhpArch\Spectrum\Memory\Memory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Memory::class)]
final class MemoryTest extends TestCase
{
    public function testRamReadsBackWhatWasWritten(): void
    {
        $memory = new Memory();
        $memory->poke(0x8000, 0x42);

        self::assertSame(0x42, $memory->peek(0x8000));
    }

    public function testPokeMasksToOneByte(): void
    {
        $memory = new Memory();
        $memory->poke(0x8000, 0x1FF);

        self::assertSame(0xFF, $memory->peek(0x8000));
    }

    public function testWritesIntoRomAreIgnored(): void
    {
        $memory = new Memory();
        $memory->loadRom(str_repeat("\xAB", Memory::ROM_SIZE));

        $memory->poke(0x0000, 0x00);

        self::assertSame(0xAB, $memory->peek(0x0000), 'ROM must be write-protected');
    }

    public function testLoadRomRejectsWrongSize(): void
    {
        $memory = new Memory();

        $this->expectException(\InvalidArgumentException::class);
        $memory->loadRom(str_repeat("\x00", 1024));
    }

    public function testAddressesWrapWithin64K(): void
    {
        $memory = new Memory();
        $memory->poke(0x0000 - 1, 0x7E); // 0xFFFF

        self::assertSame(0x7E, $memory->peek(0xFFFF));
        self::assertSame(0x7E, $memory->peek(-1));
    }

    public function testWord16IsLittleEndian(): void
    {
        $memory = new Memory();
        $memory->poke16(0x8000, 0xBEEF);

        self::assertSame(0xEF, $memory->peek(0x8000), 'low byte first');
        self::assertSame(0xBE, $memory->peek(0x8001), 'high byte second');
        self::assertSame(0xBEEF, $memory->peek16(0x8000));
    }

    public function testResetClearsRamButNotRom(): void
    {
        $memory = new Memory();
        $memory->loadRom(str_repeat("\xCD", Memory::ROM_SIZE));
        $memory->poke(0x8000, 0x99);

        $memory->reset();

        self::assertSame(0x00, $memory->peek(0x8000), 'RAM cleared');
        self::assertSame(0xCD, $memory->peek(0x0000), 'ROM preserved');
    }
}
