<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Tape;

use PhpArch\Spectrum\Tape\TapeDeck;
use PhpArch\Spectrum\Tape\TapeWriter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TapeDeck::class)]
#[CoversClass(TapeWriter::class)]
final class TapeDeckTest extends TestCase
{
    public function testParsesBlocksFlagsAndData(): void
    {
        $tap = TapeWriter::tape([[0x00, 'HEADER'], [0xFF, 'DATA']]);
        $deck = TapeDeck::fromString($tap);

        self::assertSame(2, $deck->count());

        $header = $deck->nextBlock();
        self::assertNotNull($header);
        self::assertTrue($header->isHeader());
        self::assertSame('HEADER', $header->data);

        $data = $deck->nextBlock();
        self::assertNotNull($data);
        self::assertSame(0xFF, $data->flag);
        self::assertSame('DATA', $data->data);
    }

    public function testNextBlockAdvancesAndEnds(): void
    {
        $deck = TapeDeck::fromString(TapeWriter::tape([[0xFF, 'X']]));

        self::assertFalse($deck->atEnd());
        self::assertNotNull($deck->nextBlock());
        self::assertTrue($deck->atEnd());
        self::assertNull($deck->nextBlock());
    }

    public function testRewind(): void
    {
        $deck = TapeDeck::fromString(TapeWriter::tape([[0xFF, 'X']]));
        $deck->nextBlock();
        $deck->rewind();

        self::assertFalse($deck->atEnd());
    }

    public function testTruncatedTailIsIgnored(): void
    {
        $good = TapeWriter::tape([[0xFF, 'OK']]);
        $deck = TapeDeck::fromString($good . "\x10\x00\x01"); // claims 16 bytes, has 1

        self::assertSame(1, $deck->count(), 'the malformed trailing block is dropped');
    }
}
