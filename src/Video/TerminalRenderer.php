<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Video;

use PhpArch\Spectrum\Memory\Memory;

/**
 * Renders the 256x192 Spectrum display into a terminal using truecolor
 * (24-bit ANSI) and the Unicode upper-half-block glyph "▀": the glyph's
 * foreground colour is the top pixel and its background colour the bottom
 * pixel, so one character cell shows two vertically-stacked pixels — the whole
 * screen becomes 256x96 character cells.
 *
 * Two Spectrum quirks live here:
 *
 *  - THE SCREEN LAYOUT IS NOT LINEAR. The 6144-byte bitmap at 0x4000 stores
 *    rows interleaved by third-of-screen, character row and pixel row, so the
 *    address of pixel row y is
 *        0x4000 | (y & 0xC0)<<5 | (y & 0x38)<<2 | (y & 0x07)<<8
 *    Colour lives separately: one attribute byte per 8x8 cell at 0x5800,
 *    holding INK (0-2), PAPER (3-5), BRIGHT (6) and FLASH (7).
 *
 *  - FLASH swaps a cell's ink and paper every 16 frames, driven by the frame
 *    counter, giving the 32-frame flashing-cursor cadence.
 */
final class TerminalRenderer
{
    public const int WIDTH  = 256;
    public const int HEIGHT = 192;

    private const int SCREEN_BASE = 0x4000;
    private const int ATTR_BASE   = 0x5800;

    private const string HALF_BLOCK = "\u{2580}"; // ▀ upper half block

    /** @var list<array{int,int,int}> RGB for palette indices 0-15. */
    private array $palette;

    /** @var list<int> xterm-256 colour index for each palette entry. */
    private array $code;

    public function __construct()
    {
        // Each colour is a 3-bit GRB selection; BRIGHT (index bit 3) lifts the
        // "on" level from 0xD7 to 0xFF. Black is 0 either way.
        //
        // We emit 256-colour (not 24-bit) escapes: they work everywhere,
        // including tmux/screen, and the Spectrum palette lands *exactly* on the
        // xterm 6x6x6 colour cube (its levels 0 / 0xD7 / 0xFF are cube steps
        // 0 / 4 / 5), so nothing is approximated.
        $cube = static fn (int $v): int => $v === 0 ? 0 : ($v === 0xFF ? 5 : 4);

        $this->palette = [];
        $this->code = [];
        for ($index = 0; $index < 16; $index++) {
            $colour = $index & 0x07;
            $level = ($index & 0x08) ? 0xFF : 0xD7;
            $r = ($colour & 0x02) ? $level : 0;
            $g = ($colour & 0x04) ? $level : 0;
            $b = ($colour & 0x01) ? $level : 0;
            $this->palette[$index] = [$r, $g, $b];
            $this->code[$index] = 16 + 36 * $cube($r) + 6 * $cube($g) + $cube($b);
        }
    }

    /** Bitmap address of the leftmost byte of pixel row y (0-191). */
    public function rowAddress(int $y): int
    {
        return self::SCREEN_BASE
            | (($y & 0xC0) << 5)
            | (($y & 0x38) << 2)
            | (($y & 0x07) << 8);
    }

    /**
     * RGB triple for a palette index (0-15).
     *
     * @return array{int,int,int}
     */
    public function rgb(int $index): array
    {
        return $this->palette[$index & 0x0F];
    }

    /**
     * Decode screen + attribute RAM into a 192x256 grid of palette indices,
     * applying BRIGHT and (for the given frame) FLASH.
     *
     * @return list<list<int>> [y][x] palette index (0-15)
     */
    public function frameBuffer(Memory $memory, int $frameCounter = 0): array
    {
        $flashOn = ($frameCounter & 0x10) !== 0;
        $rows = [];

        for ($y = 0; $y < self::HEIGHT; $y++) {
            $rowBase = $this->rowAddress($y);
            $attrRow = self::ATTR_BASE + (($y >> 3) << 5);
            $line = [];

            for ($cx = 0; $cx < 32; $cx++) {
                $bits = $memory->peek($rowBase + $cx);
                $attr = $memory->peek($attrRow + $cx);

                $ink = $attr & 0x07;
                $paper = ($attr >> 3) & 0x07;
                if (($attr & 0x80) && $flashOn) {
                    [$ink, $paper] = [$paper, $ink];
                }
                $bright = ($attr & 0x40) ? 0x08 : 0x00;
                $inkIndex = $ink | $bright;
                $paperIndex = $paper | $bright;

                for ($bit = 7; $bit >= 0; $bit--) {
                    $line[] = (($bits >> $bit) & 1) ? $inkIndex : $paperIndex;
                }
            }
            $rows[] = $line;
        }

        return $rows;
    }

    /**
     * Render the full-resolution display: 256x96 half-block cells. Because a
     * character cell is about 1 wide : 2 tall, packing one pixel wide and two
     * pixels tall per cell makes each pixel square — so the picture keeps the
     * Spectrum's correct 4:3 shape.
     */
    public function render(Memory $memory, int $frameCounter = 0): string
    {
        return $this->emitHalfBlocks($this->frameBuffer($memory, $frameCounter));
    }

    /**
     * Render at half resolution: the 256x192 picture is downsampled 2:1 to
     * 128x96 pixels, then drawn as 128x48 half-block cells. It still uses
     * half-blocks, so the aspect ratio stays correct (4:3) — it just fits a
     * normal terminal, at the cost of sharpness.
     */
    public function renderScaled(Memory $memory, int $frameCounter = 0): string
    {
        return $this->emitHalfBlocks($this->downscaledFrameBuffer($memory, $frameCounter));
    }

    /**
     * Pick the correct-aspect view that fits the terminal: full-resolution
     * half-blocks (256x96) when there is room both ways, otherwise the
     * downsampled half-block view (128x48).
     */
    public function renderFit(Memory $memory, int $frameCounter, int $columns, int $rows): string
    {
        return ($columns >= self::WIDTH && $rows >= self::HEIGHT >> 1)
            ? $this->render($memory, $frameCounter)
            : $this->renderScaled($memory, $frameCounter);
    }

    /**
     * Emit a palette-index grid as half-block lines. Colour escapes are only
     * written when the ink/paper changes, keeping the output compact.
     *
     * @param list<list<int>> $fb Rows of palette indices; an even row count.
     */
    private function emitHalfBlocks(array $fb): string
    {
        $out = '';
        $height = count($fb);
        $width = $height > 0 ? count($fb[0]) : 0;

        for ($cy = 0; $cy < $height; $cy += 2) {
            $top = $fb[$cy];
            $bottom = $fb[$cy + 1];
            $lastFg = -1;
            $lastBg = -1;

            for ($x = 0; $x < $width; $x++) {
                $fg = $top[$x];
                $bg = $bottom[$x];
                if ($fg !== $lastFg) {
                    $out .= "\e[38;5;{$this->code[$fg]}m";
                    $lastFg = $fg;
                }
                if ($bg !== $lastBg) {
                    $out .= "\e[48;5;{$this->code[$bg]}m";
                    $lastBg = $bg;
                }
                $out .= self::HALF_BLOCK;
            }
            $out .= "\e[0m\n";
        }

        return $out;
    }

    /**
     * Build a 96x128 palette-index grid by downsampling each 2x2 pixel block to
     * one pixel. A 2x2 block sits inside one 8x8 attribute cell, so we take its
     * colours and light the output pixel as ink if *any* of the four source
     * pixels is set — which keeps thin strokes (like text) visible.
     *
     * @return list<list<int>>
     */
    private function downscaledFrameBuffer(Memory $memory, int $frameCounter): array
    {
        $flashOn = ($frameCounter & 0x10) !== 0;
        $rows = [];

        for ($oy = 0; $oy < self::HEIGHT >> 1; $oy++) {
            $sy = $oy << 1;
            $attrRow = self::ATTR_BASE + (($sy >> 3) << 5);
            $line = [];

            for ($ox = 0; $ox < self::WIDTH >> 1; $ox++) {
                $sx = $ox << 1;
                $attr = $memory->peek($attrRow + ($sx >> 3));

                $ink = $attr & 0x07;
                $paper = ($attr >> 3) & 0x07;
                if (($attr & 0x80) && $flashOn) {
                    [$ink, $paper] = [$paper, $ink];
                }
                $bright = ($attr & 0x40) ? 0x08 : 0x00;

                $set = $this->pixelSet($memory, $sx, $sy)
                    || $this->pixelSet($memory, $sx + 1, $sy)
                    || $this->pixelSet($memory, $sx, $sy + 1)
                    || $this->pixelSet($memory, $sx + 1, $sy + 1);

                $line[] = ($set ? $ink : $paper) | $bright;
            }
            $rows[] = $line;
        }

        return $rows;
    }

    private function pixelSet(Memory $memory, int $x, int $y): bool
    {
        $byte = $memory->peek($this->rowAddress($y) + ($x >> 3));

        return (($byte >> (7 - ($x & 7))) & 1) === 1;
    }
}
