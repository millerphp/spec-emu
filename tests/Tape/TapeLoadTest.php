<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Tape;

use PhpArch\Spectrum\Io\Typist;
use PhpArch\Spectrum\Machine\Spectrum48;
use PhpArch\Spectrum\Tape\TapeDeck;
use PhpArch\Spectrum\Tape\TapeWriter;
use PhpArch\Spectrum\Video\TextRenderer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end: a generated .TAP holding an auto-running BASIC program is loaded
 * through the real ROM's LOAD "" and its output appears on screen.
 *
 * Requires roms/48.rom; skipped if absent.
 */
#[Group('boot')]
final class TapeLoadTest extends TestCase
{
    public function testLoadsAndRunsABasicProgramFromTape(): void
    {
        $rom = __DIR__ . '/../../roms/48.rom';
        if (!is_file($rom)) {
            self::markTestSkipped('roms/48.rom not present');
        }

        // 10 PRINT "TAPE OK"  (autostart line 10)
        $body = "\xF5\x22TAPE OK\x22\x0D";
        $program = "\x00\x0A" . pack('v', strlen($body)) . $body;
        $header = chr(0) . str_pad('PROG', 10)
            . pack('v', strlen($program)) . pack('v', 10) . pack('v', strlen($program));
        $tap = TapeWriter::tape([[0x00, $header], [0xFF, $program]]);

        $spectrum = new Spectrum48();
        $spectrum->loadRomFile($rom);
        $spectrum->reset();
        for ($i = 0; $i < 150; $i++) {
            $spectrum->runFrame();
        }
        $spectrum->insertTape(TapeDeck::fromString($tap));

        (new Typist($spectrum->keyboard, fn () => $spectrum->runFrame()))->type("j\"\"\n"); // LOAD ""
        for ($i = 0; $i < 200; $i++) {
            $spectrum->runFrame();
        }

        $screen = (new TextRenderer())->render($spectrum->memory, colour: false);
        self::assertStringContainsString('TAPE OK', $screen, 'program loaded from tape and ran');
    }
}
