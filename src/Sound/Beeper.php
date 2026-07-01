<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Sound;

/**
 * The Spectrum beeper: a single-bit speaker driven by bit 4 of port 0xFE. All
 * sound — BASIC's BEEP, a game's music — is the CPU flipping that bit rapidly;
 * the toggling frequency is the pitch.
 *
 * We record each transition with the T-state at which it happened, then, at the
 * end of each frame, resample that 1-bit waveform to PCM at the audio rate. A
 * high bit becomes +amplitude, a low bit -amplitude — a square wave, just like
 * the real speaker cone.
 */
final class Beeper
{
    private const int AMPLITUDE = 0x2000;

    private int $level = 0;
    private int $frameStartLevel = 0;

    /** @var list<array{int,int}> (T-state, level) transitions within this frame. */
    private array $transitions = [];

    public function __construct(
        private readonly int $sampleRate = 44100,
        private readonly int $frameTStates = 69888,
    ) {}

    public function reset(): void
    {
        $this->level = 0;
        $this->frameStartLevel = 0;
        $this->transitions = [];
    }

    /** Record the speaker bit (bit 4 of an OUT to 0xFE) at a frame T-state. */
    public function write(int $speakerBit, int $tState): void
    {
        $bit = $speakerBit & 1;
        if ($bit !== $this->level) {
            $this->level = $bit;
            $this->transitions[] = [$tState, $bit];
        }
    }

    /** Samples per emulated frame (the audio produced in 1/50 s). */
    public function samplesPerFrame(): int
    {
        return intdiv($this->sampleRate, 50);
    }

    /**
     * Produce this frame's PCM samples and reset for the next frame, carrying
     * the current level across the boundary.
     *
     * @return list<int> signed 16-bit samples
     */
    public function drainFrame(): array
    {
        $count = $this->samplesPerFrame();
        $transitions = $this->transitions;
        $total = count($transitions);

        $samples = [];
        $level = $this->frameStartLevel;
        $index = 0;
        for ($i = 0; $i < $count; $i++) {
            $tState = intdiv($i * $this->frameTStates, $count);
            while ($index < $total && $transitions[$index][0] <= $tState) {
                $level = $transitions[$index][1];
                $index++;
            }
            $samples[] = $level === 1 ? self::AMPLITUDE : -self::AMPLITUDE;
        }

        $this->frameStartLevel = $this->level;
        $this->transitions = [];

        return $samples;
    }
}
