<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Tape;

use PhpArch\Spectrum\Cpu\Z80;
use PhpArch\Spectrum\Memory\Memory;
use PhpArch\Spectrum\Tape\TapeDeck;
use PhpArch\Spectrum\Tape\TapeRecorder;
use PhpArch\Spectrum\Tape\TapeSaver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TapeSaver::class)]
#[CoversClass(TapeRecorder::class)]
final class TapeSaverTest extends TestCase
{
    public function testTrappingSaBytesRecordsTheBlockFromMemory(): void
    {
        $memory = new Memory();
        foreach (str_split('HI!') as $i => $c) {
            $memory->poke(0x9000 + $i, ord($c));
        }
        $memory->poke16(0x8000, 0x1234); // return address SA-BYTES was called with

        $cpu = new Z80($memory);
        $cpu->reset();
        $cpu->pc = TapeSaver::SA_BYTES;
        $cpu->a = 0xFF;          // data block
        $cpu->ix = 0x9000;
        $cpu->setDe(3);
        $cpu->sp = 0x8000;

        $recorder = new TapeRecorder();
        $cpu->setTrap(TapeSaver::SA_BYTES, (new TapeSaver($cpu, $memory, $recorder))->save(...));

        $cpu->step();

        self::assertSame(1, $recorder->blockCount());
        self::assertSame(0x1234, $cpu->pc, 'returned to caller');
        self::assertSame(Z80::FLAG_C, $cpu->f & Z80::FLAG_C, 'success');

        // The recorded .TAP round-trips through the parser.
        $block = TapeDeck::fromString($recorder->toTap())->nextBlock();
        self::assertNotNull($block);
        self::assertSame(0xFF, $block->flag);
        self::assertSame('HI!', $block->data);
    }
}
