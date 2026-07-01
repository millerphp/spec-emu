<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Io;

use PhpArch\Spectrum\Io\Keyboard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Keyboard::class)]
final class KeyboardTest extends TestCase
{
    public function testNothingPressedReadsAllHigh(): void
    {
        self::assertSame(0x1F, (new Keyboard())->sense(0xFE));
    }

    public function testPressClearsTheKeyBitInItsHalfRow(): void
    {
        $keyboard = new Keyboard();
        $keyboard->press('Z'); // row 0 (port 0xFE), bit 1

        self::assertSame(0x1D, $keyboard->sense(0xFE), 'bit 1 pulled low');
        self::assertSame(0x1F, $keyboard->sense(0xFD), 'a different half-row is unaffected');
    }

    public function testReleaseRestoresTheBit(): void
    {
        $keyboard = new Keyboard();
        $keyboard->press('Z');
        $keyboard->release('Z');

        self::assertSame(0x1F, $keyboard->sense(0xFE));
    }

    public function testCapsShiftIsBitZeroOfRowZero(): void
    {
        $keyboard = new Keyboard();
        $keyboard->press(Keyboard::CAPS_SHIFT);

        self::assertSame(0x1E, $keyboard->sense(0xFE));
    }

    public function testSelectingMultipleHalfRowsAndsThemTogether(): void
    {
        $keyboard = new Keyboard();
        $keyboard->press('A');     // row 1, bit 0
        $keyboard->press('ENTER'); // row 6, bit 0

        // A read that pulls all rows low (high byte 0) sees both pressed keys.
        self::assertSame(0x1E, $keyboard->sense(0x00));
    }

    public function testReleaseAllClearsEverything(): void
    {
        $keyboard = new Keyboard();
        $keyboard->press('Q');
        $keyboard->press('SPACE');
        $keyboard->releaseAll();

        self::assertSame(0x1F, $keyboard->sense(0x00));
    }

    public function testPositionLookup(): void
    {
        $keyboard = new Keyboard();

        self::assertSame([6, 0], $keyboard->position('ENTER'));
        self::assertSame([0, 2], $keyboard->position('X'));
        self::assertSame([7, 1], $keyboard->position(Keyboard::SYM_SHIFT));
    }

    public function testUnknownKeyThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Keyboard())->press('F1');
    }
}
