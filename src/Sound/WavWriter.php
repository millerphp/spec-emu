<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Sound;

/**
 * Writes 16-bit signed mono PCM samples to a standard RIFF/WAVE file — enough
 * to save what the beeper produced and play it back anywhere.
 */
final class WavWriter
{
    /**
     * @param list<int> $samples signed 16-bit mono PCM
     */
    public static function write(string $path, array $samples, int $sampleRate = 44100): void
    {
        $pcm = pack('v*', ...array_map(static fn (int $s): int => $s & 0xFFFF, $samples));

        $byteRate = $sampleRate * 2; // mono, 2 bytes/sample
        $header = 'RIFF'
            . pack('V', 36 + strlen($pcm))
            . 'WAVE'
            . 'fmt ' . pack('V', 16) . pack('v', 1) . pack('v', 1)
            . pack('V', $sampleRate) . pack('V', $byteRate) . pack('v', 2) . pack('v', 16)
            . 'data' . pack('V', strlen($pcm));

        file_put_contents($path, $header . $pcm);
    }
}
