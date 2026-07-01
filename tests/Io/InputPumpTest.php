<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Io;

use PhpArch\Spectrum\Io\InputPump;
use PhpArch\Spectrum\Io\Keyboard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(InputPump::class)]
final class InputPumpTest extends TestCase
{
    public function testAKeyIsHeldThenReleasedAcrossFrames(): void
    {
        $keyboard = new Keyboard();
        $pump = new InputPump($keyboard, holdFrames: 3, gapFrames: 2);
        $pump->feed('1'); // row 3, bit 0 (port 0xF7)

        // Held for three ticks...
        for ($i = 0; $i < 3; $i++) {
            $pump->tick();
            self::assertSame(0x1E, $keyboard->sense(0xF7), "pressed on tick $i");
        }
        // ...then released.
        $pump->tick();
        self::assertSame(0x1F, $keyboard->sense(0xF7), 'released after hold');
    }

    public function testCharactersArePlayedOutOneAtATime(): void
    {
        $keyboard = new Keyboard();
        $pump = new InputPump($keyboard, holdFrames: 1, gapFrames: 1);
        $pump->feed('12'); // '1' then '2'

        $pump->tick();                                   // press '1'
        self::assertSame(0x1E, $keyboard->sense(0xF7), "'1' down");
        $pump->tick();                                   // release '1'
        $pump->tick();                                   // gap
        $pump->tick();                                   // press '2' (row 3, bit 1)
        self::assertSame(0x1D, $keyboard->sense(0xF7), "'2' down");
    }

    public function testBusyReflectsPendingInput(): void
    {
        $pump = new InputPump(new Keyboard());
        self::assertFalse($pump->busy());

        $pump->feed('A');
        self::assertTrue($pump->busy());
    }

    public function testEscapeSequencesAreDropped(): void
    {
        $pump = new InputPump(new Keyboard());
        $pump->feed("\e[A");     // an up-arrow escape sequence
        self::assertFalse($pump->busy(), 'arrow-key escapes are ignored for now');
    }
}
