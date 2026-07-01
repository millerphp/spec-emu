<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Ula;

use PhpArch\Spectrum\Io\Keyboard;
use PhpArch\Spectrum\Ula\Ula;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Ula::class)]
final class UlaTest extends TestCase
{
    private function ula(): Ula
    {
        return new Ula(new Keyboard());
    }

    // --- Contention timing -------------------------------------------------

    public function testNoContentionBeforeDisplayStarts(): void
    {
        self::assertSame(0, $this->ula()->contention(0));
        self::assertSame(0, $this->ula()->contention(14334));
    }

    public function testContentionFollowsTheSixToZeroPattern(): void
    {
        $ula = $this->ula();
        // The first pixel-fetch T-state stalls 6, then 5,4,3,2,1,0,0.
        self::assertSame(6, $ula->contention(14335));
        self::assertSame(5, $ula->contention(14336));
        self::assertSame(4, $ula->contention(14337));
        self::assertSame(0, $ula->contention(14335 + 6));
        self::assertSame(0, $ula->contention(14335 + 7));
        self::assertSame(6, $ula->contention(14335 + 8), 'pattern repeats every 8');
    }

    public function testNoContentionDuringBorderPortionOfLine(): void
    {
        // Pixel fetch is 128 T-states; the rest of the 224-T line is border.
        self::assertSame(0, $this->ula()->contention(14335 + 128));
    }

    public function testNoContentionOutsideTheFrame(): void
    {
        self::assertSame(0, $this->ula()->contention(Ula::TSTATES_PER_FRAME));
        self::assertSame(0, $this->ula()->contention(-1));
    }

    // --- I/O ---------------------------------------------------------------

    public function testWriteToEvenPortSetsBorderColour(): void
    {
        $ula = $this->ula();
        $ula->writePort(0xFE, 0x02); // blue border
        self::assertSame(2, $ula->borderColour);

        $ula->writePort(0x00FE, 0x07); // white
        self::assertSame(7, $ula->borderColour);
    }

    public function testOddPortWriteDoesNotTouchBorder(): void
    {
        $ula = $this->ula();
        $ula->writePort(0xFE, 0x03);
        $ula->writePort(0x00FF, 0x00); // odd port — not the ULA
        self::assertSame(3, $ula->borderColour);
    }

    public function testKeyboardReadWithNoKeysPressed(): void
    {
        // No keys down: bits 0-4 all 1, bits 5 & 7 high, bit 6 (EAR) low.
        self::assertSame(0xBF, $this->ula()->readPort(0xFEFE));
    }

    public function testUnclaimedOddPortReadsIdleBus(): void
    {
        self::assertSame(0xFF, $this->ula()->readPort(0x00FF));
    }
}
