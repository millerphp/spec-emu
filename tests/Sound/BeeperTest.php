<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Sound;

use PhpArch\Spectrum\Sound\Beeper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Beeper::class)]
final class BeeperTest extends TestCase
{
    private const int HIGH = 0x2000;
    private const int LOW = -0x2000;

    public function testSamplesPerFrameIsSampleRateOver50(): void
    {
        self::assertSame(882, (new Beeper(44100))->samplesPerFrame());
        self::assertSame(20, (new Beeper(1000))->samplesPerFrame());
    }

    public function testSilenceIsAConstantLowLevel(): void
    {
        $samples = (new Beeper(1000, 1000))->drainFrame();

        self::assertCount(20, $samples);
        self::assertSame([self::LOW], array_unique($samples), 'flat at the low level');
    }

    public function testATransitionSplitsTheFrame(): void
    {
        $beeper = new Beeper(sampleRate: 1000, frameTStates: 1000);
        $beeper->write(1, 500); // speaker goes high halfway through the frame

        $samples = $beeper->drainFrame();

        self::assertSame(self::LOW, $samples[0], 'low before the transition');
        self::assertSame(self::HIGH, $samples[19], 'high after it');
        self::assertSame(self::LOW, $samples[9]);
        self::assertSame(self::HIGH, $samples[10], 'transition at t=500 -> sample 10');
    }

    public function testLevelCarriesToTheNextFrame(): void
    {
        $beeper = new Beeper(sampleRate: 1000, frameTStates: 1000);
        $beeper->write(1, 0);
        $beeper->drainFrame();

        // No writes this frame — it should stay high.
        self::assertSame([self::HIGH], array_unique($beeper->drainFrame()));
    }

    public function testRepeatedSameLevelIsNotRecordedTwice(): void
    {
        $beeper = new Beeper(sampleRate: 1000, frameTStates: 1000);
        $beeper->write(1, 100);
        $beeper->write(1, 200); // same level again: no effect
        $beeper->write(0, 500);

        $samples = $beeper->drainFrame();
        self::assertSame(self::HIGH, $samples[2]);  // high from t=100
        self::assertSame(self::LOW, $samples[10]);  // low from t=500
    }
}
