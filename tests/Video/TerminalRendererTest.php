<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Video;

use PhpArch\Spectrum\Memory\Memory;
use PhpArch\Spectrum\Video\TerminalRenderer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TerminalRenderer::class)]
final class TerminalRendererTest extends TestCase
{
    // --- The non-linear screen address layout ------------------------------

    public function testRowAddressInterleaving(): void
    {
        $r = new TerminalRenderer();

        self::assertSame(0x4000, $r->rowAddress(0));
        self::assertSame(0x4100, $r->rowAddress(1), 'next pixel row is +0x100');
        self::assertSame(0x4020, $r->rowAddress(8), 'next char row is +0x20');
        self::assertSame(0x4800, $r->rowAddress(64), 'second third starts at 0x4800');
        self::assertSame(0x5000, $r->rowAddress(128), 'third third at 0x5000');
        self::assertSame(0x57E0, $r->rowAddress(191), 'last pixel row');
    }

    // --- Palette -----------------------------------------------------------

    public function testPalette(): void
    {
        $r = new TerminalRenderer();

        self::assertSame([0, 0, 0], $r->rgb(0), 'black');
        self::assertSame([0xD7, 0, 0], $r->rgb(2), 'normal red');
        self::assertSame([0xFF, 0, 0], $r->rgb(2 | 0x08), 'bright red');
        self::assertSame([0xD7, 0xD7, 0xD7], $r->rgb(7), 'normal white');
        self::assertSame([0, 0, 0xD7], $r->rgb(1), 'normal blue');
    }

    // --- Decoding bitmap + attributes --------------------------------------

    public function testFrameBufferAppliesInkAndPaper(): void
    {
        $memory = new Memory();
        $memory->poke(0x4000, 0x80);           // top-left pixel set (bit 7)
        $memory->poke(0x5800, 0x02 | (0x05 << 3)); // ink=red(2), paper=cyan(5)

        $fb = (new TerminalRenderer())->frameBuffer($memory);

        self::assertSame(2, $fb[0][0], 'set pixel takes the ink colour');
        self::assertSame(5, $fb[0][1], 'clear pixel takes the paper colour');
        self::assertSame(5, $fb[0][7], 'rest of the cell is paper');
    }

    public function testFrameBufferAppliesBright(): void
    {
        $memory = new Memory();
        $memory->poke(0x4000, 0x80);
        $memory->poke(0x5800, 0x02 | 0x40); // red ink, BRIGHT set

        $fb = (new TerminalRenderer())->frameBuffer($memory);

        self::assertSame(2 | 0x08, $fb[0][0], 'bright red index');
    }

    public function testFlashSwapsInkAndPaperOnAlternatePhases(): void
    {
        $memory = new Memory();
        $memory->poke(0x4000, 0x00);            // all pixels clear (paper)
        $memory->poke(0x5800, 0x80 | (0x07 << 3)); // FLASH set, paper=white(7)

        $renderer = new TerminalRenderer();

        // Flash off: a clear pixel shows paper (white, 7).
        self::assertSame(7, $renderer->frameBuffer($memory, 0)[0][0]);
        // Flash on (bit 4 of frame counter): ink and paper swap -> ink (0).
        self::assertSame(0, $renderer->frameBuffer($memory, 0x10)[0][0]);
    }

    // --- ANSI output shape -------------------------------------------------

    public function testRenderProducesNinetySixHalfBlockLines(): void
    {
        $render = (new TerminalRenderer())->render(new Memory());

        self::assertSame(96, substr_count($render, "\n"), '192 pixel rows / 2');
        self::assertStringContainsString("\u{2580}", $render, 'uses the half-block glyph');
        self::assertStringContainsString("\e[38;5;", $render, 'uses 256-colour foreground');
        self::assertStringContainsString("\e[48;5;", $render, 'uses 256-colour background');
    }

    // --- Downscaled rendering ----------------------------------------------

    public function testScaledRenderIsHalfSize(): void
    {
        $render = (new TerminalRenderer())->renderScaled(new Memory());
        $firstLine = (string) strstr($render, "\n", true);

        self::assertSame(48, substr_count($render, "\n"), '96 downsampled rows / 2');
        self::assertSame(128, mb_substr_count($firstLine, "\u{2580}"), '128 cells wide');
    }

    public function testScaledRenderKeepsInkWhenAnySourcePixelIsSet(): void
    {
        $memory = new Memory();
        $memory->poke(0x5800, 0x02 | (0x05 << 3)); // ink=red(2), paper=cyan(5)
        $memory->poke(0x4000, 0x80);               // one pixel of the 2x2 block set

        // The top-left downsampled pixel should take the ink colour (red).
        // Red (215,0,0) maps to xterm-256 cube index 16 + 36*4 = 160.
        self::assertStringContainsString("\e[38;5;160m", (new TerminalRenderer())->renderScaled($memory));
    }

    public function testRenderFitChoosesByWidthAndHeight(): void
    {
        $renderer = new TerminalRenderer();
        $memory = new Memory();

        // Wide and tall enough -> full-resolution 256x96.
        self::assertSame(96, substr_count($renderer->renderFit($memory, 0, 300, 100), "\n"));
        // Too narrow -> downscaled 128x48.
        self::assertSame(48, substr_count($renderer->renderFit($memory, 0, 120, 100), "\n"));
        // Too short -> downscaled 128x48.
        self::assertSame(48, substr_count($renderer->renderFit($memory, 0, 300, 40), "\n"));
    }
}
