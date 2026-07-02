<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Tape;

use PhpArch\Spectrum\Io\Typist;
use PhpArch\Spectrum\Machine\Spectrum48;
use PhpArch\Spectrum\Tape\TapeDeck;
use PhpArch\Spectrum\Tape\TapeRecorder;
use PhpArch\Spectrum\Video\TextRenderer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The read/write requirement, end to end: type a program, SAVE it to a .TAP,
 * then LOAD it into a fresh machine and RUN it — its output should return.
 *
 * Requires roms/48.rom; skipped if absent.
 */
#[Group('boot')]
final class TapeRoundTripTest extends TestCase
{
    private const string ROM = __DIR__ . '/../../roms/48.rom';

    private function booted(): Spectrum48
    {
        if (!is_file(self::ROM)) {
            self::markTestSkipped('roms/48.rom not present');
        }
        $spectrum = new Spectrum48();
        $spectrum->loadRomFile(self::ROM);
        $spectrum->reset();
        for ($i = 0; $i < 150; $i++) {
            $spectrum->runFrame();
        }

        return $spectrum;
    }

    public function testSaveThenLoadAndRunAcrossMachines(): void
    {
        // Machine A: type 10 PRINT "saved ok", then SAVE "x".
        $a = $this->booted();
        $recorder = new TapeRecorder();
        $a->recordTape($recorder);
        $typeA = new Typist($a->keyboard, fn () => $a->runFrame());
        $typeA->type("10 p\"saved ok\"\n"); // 10 PRINT "saved ok"
        $typeA->type("s\"x\"\n ");          // SAVE "x", then a key to "start the tape"
        for ($i = 0; $i < 250; $i++) {       // header, the ~1s inter-block pause, then data
            $a->runFrame();
        }
        self::assertSame(2, $recorder->blockCount(), 'header + data saved');

        // Machine B: LOAD "" the recorded tape and RUN it.
        $b = $this->booted();
        $b->insertTape(TapeDeck::fromString($recorder->toTap()));
        $typeB = new Typist($b->keyboard, fn () => $b->runFrame());
        $typeB->type("j\"\"\n"); // LOAD ""
        for ($i = 0; $i < 100; $i++) {
            $b->runFrame();
        }
        $typeB->type("r\n");     // RUN
        for ($i = 0; $i < 60; $i++) {
            $b->runFrame();
        }

        $screen = (new TextRenderer())->render($b->memory, colour: false);
        self::assertStringContainsString('saved ok', $screen, 'the SAVEd program loaded and ran');
    }
}
