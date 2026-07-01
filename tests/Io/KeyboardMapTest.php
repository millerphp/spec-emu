<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Io;

use PhpArch\Spectrum\Io\Keyboard;
use PhpArch\Spectrum\Io\KeyboardMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(KeyboardMap::class)]
final class KeyboardMapTest extends TestCase
{
    public function testLowercaseLetterIsASingleKey(): void
    {
        self::assertSame(['A'], KeyboardMap::translate('a'));
    }

    public function testUppercaseLetterNeedsCapsShift(): void
    {
        self::assertSame([Keyboard::CAPS_SHIFT, 'A'], KeyboardMap::translate('A'));
    }

    public function testDigit(): void
    {
        self::assertSame(['5'], KeyboardMap::translate('5'));
    }

    public function testSpaceAndEnter(): void
    {
        self::assertSame([Keyboard::SPACE], KeyboardMap::translate(' '));
        self::assertSame([Keyboard::ENTER], KeyboardMap::translate("\n"));
        self::assertSame([Keyboard::ENTER], KeyboardMap::translate("\r"));
    }

    public function testSymbolsUseSymShift(): void
    {
        self::assertSame([Keyboard::SYM_SHIFT, 'K'], KeyboardMap::translate('+'));
        self::assertSame([Keyboard::SYM_SHIFT, 'P'], KeyboardMap::translate('"'));
        self::assertSame([Keyboard::SYM_SHIFT, '8'], KeyboardMap::translate('('));
    }

    public function testBackspaceIsCapsShiftZero(): void
    {
        self::assertSame([Keyboard::CAPS_SHIFT, '0'], KeyboardMap::translate("\x7F"));
    }

    public function testUntypableCharacterIsEmpty(): void
    {
        self::assertSame([], KeyboardMap::translate('`'));
    }
}
