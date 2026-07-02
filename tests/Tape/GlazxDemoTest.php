<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Tape;

use PhpArch\Spectrum\Io\Typist;
use PhpArch\Spectrum\Machine\Spectrum48;
use PhpArch\Spectrum\Tape\TapeDeck;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The whole stack, proven on a real game: load the bundled MIT-licensed GLAZX
 * (by Eugeny Novikov) from tape through the real ROM, and confirm it runs,
 * draws to the screen, and drives the beeper.
 *
 * Requires roms/48.rom and tapes/glazx48.tap; skipped if either is absent.
 */
#[Group('boot')]
final class GlazxDemoTest extends TestCase
{
    public function testTheBundledGameLoadsRunsAndMakesSound(): void
    {
        $rom = __DIR__ . '/../../roms/48.rom';
        $tap = __DIR__ . '/../../tapes/glazx48.tap';
        if (!is_file($rom) || !is_file($tap)) {
            self::markTestSkipped('roms/48.rom and/or tapes/glazx48.tap not present');
        }

        $spectrum = new Spectrum48();
        $spectrum->loadRomFile($rom);
        $spectrum->reset();
        for ($i = 0; $i < 150; $i++) {
            $spectrum->runFrame();
        }
        $spectrum->insertTape(TapeDeck::fromString((string) file_get_contents($tap)));

        $samples = [];
        $spectrum->captureAudio(function (array $frame) use (&$samples): void {
            array_push($samples, ...$frame);
        });

        (new Typist($spectrum->keyboard, fn () => $spectrum->runFrame()))->type("j\"\"\n"); // LOAD ""
        for ($i = 0; $i < 400; $i++) {
            $spectrum->runFrame();
        }

        // It runs from RAM (its own code), not idling in the ROM.
        self::assertGreaterThanOrEqual(0x4000, $spectrum->cpu->pc, 'executing the game, not the ROM loop');

        // Something is on screen (the game draws graphics, not a blank page).
        $painted = 0;
        foreach ($spectrum->video->frameBuffer($spectrum->memory) as $row) {
            foreach ($row as $pixel) {
                if ($pixel !== 7) { // 7 = white paper
                    $painted++;
                }
            }
        }
        self::assertGreaterThan(1000, $painted, 'the game drew to the screen');

        // The beeper was driven (the speaker bit flipped).
        $changes = 0;
        for ($i = 1, $n = count($samples); $i < $n; $i++) {
            if (($samples[$i] >= 0) !== ($samples[$i - 1] >= 0)) {
                $changes++;
            }
        }
        self::assertGreaterThan(100, $changes, 'the game produced beeper sound');
    }
}
