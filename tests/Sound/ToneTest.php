<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Sound;

use PhpArch\Spectrum\Machine\Spectrum48;
use PhpArch\Spectrum\Sound\WavWriter;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end: a Z80 routine that toggles the speaker bit produces PCM at the
 * expected pitch. Needs no ROM — the routine is self-contained.
 */
final class ToneTest extends TestCase
{
    public function testSquareWaveRoutineProducesTheExpectedFrequency(): void
    {
        $delay = 100;
        // LD A,0x10 ; loop: OUT (0xFE),A ; LD B,delay ; DJNZ $ ; XOR 0x10 ; JR loop
        $program = [0x3E, 0x10, 0xD3, 0xFE, 0x06, $delay, 0x10, 0xFE, 0xEE, 0x10, 0x18, 0xF6];

        $machine = new Spectrum48();
        $machine->reset();
        foreach ($program as $i => $byte) {
            $machine->memory->poke(0x8000 + $i, $byte);
        }
        $machine->cpu->pc = 0x8000;

        $samples = [];
        $machine->captureAudio(function (array $frame) use (&$samples): void {
            array_push($samples, ...$frame);
        });
        for ($i = 0; $i < 15; $i++) {
            $machine->runFrame();
        }

        $changes = 0;
        for ($i = 1, $n = count($samples); $i < $n; $i++) {
            if (($samples[$i] >= 0) !== ($samples[$i - 1] >= 0)) {
                $changes++;
            }
        }
        $measured = $changes / 2 / (count($samples) / 44100);
        $expected = 3_500_000 / (64 + 26 * $delay); // ~1314 Hz

        self::assertEqualsWithDelta($expected, $measured, $expected * 0.05, 'within 5% of the target pitch');
    }

    public function testWavFileHasAValidRiffHeader(): void
    {
        $path = sys_get_temp_dir() . '/spectrum-tone-test.wav';
        WavWriter::write($path, array_fill(0, 100, 0x2000), 44100);

        $bytes = (string) file_get_contents($path);
        unlink($path);

        self::assertStringStartsWith('RIFF', $bytes);
        self::assertSame('WAVE', substr($bytes, 8, 4));
        self::assertSame(44 + 200, strlen($bytes), 'header + 100 x 16-bit samples');
    }
}
