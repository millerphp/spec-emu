<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Tape;

use PhpArch\Spectrum\Cpu\Z80;
use PhpArch\Spectrum\Memory\Memory;
use PhpArch\Spectrum\Tape\TapBlock;
use PhpArch\Spectrum\Tape\TapeDeck;
use PhpArch\Spectrum\Tape\TapeLoader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Exercises the LD-BYTES trap directly: set up the registers the ROM would,
 * fire the trap, and check the block landed in memory and control returned.
 */
#[CoversClass(TapeLoader::class)]
final class TapeLoaderTest extends TestCase
{
    private function cpuAtTrap(Memory $memory, int $flag, int $address, int $length, bool $load = true): Z80
    {
        $memory->poke16(0x8000, 0x1234); // the return address LD-BYTES was called with

        $cpu = new Z80($memory);
        $cpu->reset();
        $cpu->pc = TapeLoader::LD_BYTES;
        $cpu->a = $flag;
        $cpu->ix = $address;
        $cpu->setDe($length);
        $cpu->sp = 0x8000;
        $cpu->f = $load ? Z80::FLAG_C : 0;

        return $cpu;
    }

    public function testLoadsAMatchingBlockAndReturnsWithCarrySet(): void
    {
        $memory = new Memory();
        $cpu = $this->cpuAtTrap($memory, flag: 0xFF, address: 0x9000, length: 5);
        $deck = new TapeDeck([new TapBlock(0xFF, 'HELLO')]);
        $cpu->setTrap(TapeLoader::LD_BYTES, (new TapeLoader($cpu, $memory, $deck))->load(...));

        $cpu->step();

        $loaded = '';
        for ($i = 0; $i < 5; $i++) {
            $loaded .= chr($memory->peek(0x9000 + $i));
        }
        self::assertSame('HELLO', $loaded);
        self::assertSame(0x1234, $cpu->pc, 'returned to the caller');
        self::assertSame(0x8002, $cpu->sp, 'stack balanced');
        self::assertSame(Z80::FLAG_C, $cpu->f & Z80::FLAG_C, 'carry set = success');
    }

    public function testFlagMismatchFailsWithCarryClearAndNoWrite(): void
    {
        $memory = new Memory();
        $memory->poke(0x9000, 0xAA);
        $cpu = $this->cpuAtTrap($memory, flag: 0x00, address: 0x9000, length: 5); // expects header
        $deck = new TapeDeck([new TapBlock(0xFF, 'HELLO')]);                      // but it's data
        $cpu->setTrap(TapeLoader::LD_BYTES, (new TapeLoader($cpu, $memory, $deck))->load(...));

        $cpu->step();

        self::assertSame(0xAA, $memory->peek(0x9000), 'nothing written on mismatch');
        self::assertSame(0, $cpu->f & Z80::FLAG_C, 'carry clear = failure');
        self::assertSame(0x1234, $cpu->pc);
    }

    public function testEndOfTapeFails(): void
    {
        $memory = new Memory();
        $cpu = $this->cpuAtTrap($memory, flag: 0xFF, address: 0x9000, length: 5);
        $cpu->setTrap(TapeLoader::LD_BYTES, (new TapeLoader($cpu, $memory, new TapeDeck([])))->load(...));

        $cpu->step();

        self::assertSame(0, $cpu->f & Z80::FLAG_C, 'no tape -> failure');
    }
}
