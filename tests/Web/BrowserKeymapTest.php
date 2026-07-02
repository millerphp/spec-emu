<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Web;

use PhpArch\Spectrum\Web\BrowserKeymap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BrowserKeymap::class)]
final class BrowserKeymapTest extends TestCase
{
    public function testLettersAndDigitsMapToTheirLabel(): void
    {
        self::assertSame(['W'], BrowserKeymap::labels('KeyW'));
        self::assertSame(['1'], BrowserKeymap::labels('Digit1'));
    }

    public function testNamedKeys(): void
    {
        self::assertSame(['ENTER'], BrowserKeymap::labels('Enter'));
        self::assertSame(['SPACE'], BrowserKeymap::labels('Space'));
        self::assertSame(['CAPS SHIFT'], BrowserKeymap::labels('ShiftLeft'));
        self::assertSame(['SYM SHIFT'], BrowserKeymap::labels('ControlLeft'));
    }

    public function testCursorKeysAreCapsShiftPlusDigit(): void
    {
        self::assertSame(['CAPS SHIFT', '5'], BrowserKeymap::labels('ArrowLeft'));
        self::assertSame(['CAPS SHIFT', '8'], BrowserKeymap::labels('ArrowRight'));
    }

    public function testUnmappedKeyIsEmpty(): void
    {
        self::assertSame([], BrowserKeymap::labels('F5'));
        self::assertSame([], BrowserKeymap::labels('MetaLeft'));
    }
}
