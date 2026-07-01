<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Video;

use PhpArch\Spectrum\Memory\Memory;

/**
 * Renders the Spectrum screen as *text*, not pixels: it reads each of the
 * 32x24 character cells' 8x8 bitmap and matches it against the ROM font to
 * recover the actual character. The result is a crisp 32x24 grid of real
 * letters that is readable in any terminal — ideal for BASIC, where the
 * half-block pixel view is too small to read.
 *
 * Each cell is coloured with its own ink (foreground) and paper (background)
 * using 256-colour ANSI, so black-on-white BASIC reads correctly on any
 * terminal theme. FLASH swaps the two on alternate frames. Cells that don't
 * match a font glyph (block/UDG graphics, a game's sprites) fall back to a
 * filled block.
 */
final class TextRenderer
{
    public const int COLUMNS = 32;
    public const int ROWS = 24;

    /** CHARS system variable: address of the character set minus 256. */
    private const int CHARS = 0x5C36;

    private const int SCREEN_BASE = 0x4000;
    private const int ATTR_BASE = 0x5800;

    /** @var list<int> xterm-256 colour index for each palette entry (0-15). */
    private array $code;

    public function __construct()
    {
        // Same exact-on-the-256-cube mapping as the pixel renderer.
        $cube = static fn (int $v): int => $v === 0 ? 0 : ($v === 0xFF ? 5 : 4);
        $this->code = [];
        for ($index = 0; $index < 16; $index++) {
            $colour = $index & 0x07;
            $level = ($index & 0x08) ? 0xFF : 0xD7;
            $r = ($colour & 0x02) ? $level : 0;
            $g = ($colour & 0x04) ? $level : 0;
            $b = ($colour & 0x01) ? $level : 0;
            $this->code[$index] = 16 + 36 * $cube($r) + 6 * $cube($g) + $cube($b);
        }
    }

    /**
     * Render the text screen: 24 lines of 32 characters. With $colour, each
     * cell carries its Spectrum ink/paper (so BASIC is black-on-white).
     */
    public function render(Memory $memory, int $frameCounter = 0, bool $colour = true): string
    {
        $font = $this->fontMap($memory);
        $flashOn = ($frameCounter & 0x10) !== 0;
        $out = '';

        for ($row = 0; $row < self::ROWS; $row++) {
            $lastFg = -1;
            $lastBg = -1;
            for ($col = 0; $col < self::COLUMNS; $col++) {
                if ($colour) {
                    $attr = $memory->peek(self::ATTR_BASE + $row * 32 + $col);
                    $ink = $attr & 0x07;
                    $paper = ($attr >> 3) & 0x07;
                    if (($attr & 0x80) && $flashOn) {
                        [$ink, $paper] = [$paper, $ink];
                    }
                    $bright = ($attr & 0x40) ? 0x08 : 0x00;
                    $fg = $this->code[$ink | $bright];
                    $bg = $this->code[$paper | $bright];
                    if ($fg !== $lastFg) {
                        $out .= "\e[38;5;{$fg}m";
                        $lastFg = $fg;
                    }
                    if ($bg !== $lastBg) {
                        $out .= "\e[48;5;{$bg}m";
                        $lastBg = $bg;
                    }
                }

                $out .= $font[$this->cellBitmap($memory, $row, $col)] ?? "\u{2588}"; // █ fallback
            }
            $out .= ($colour ? "\e[0m" : '') . "\n";
        }

        return $out;
    }

    /** The eight bytes of a character cell, as a lookup key. */
    private function cellBitmap(Memory $memory, int $row, int $col): string
    {
        $key = '';
        for ($line = 0; $line < 8; $line++) {
            $y = $row * 8 + $line;
            $addr = self::SCREEN_BASE
                | (($y & 0xC0) << 5) | (($y & 0x38) << 2) | (($y & 0x07) << 8) | $col;
            $key .= chr($memory->peek($addr));
        }

        return $key;
    }

    /**
     * Map of font bitmap (8 bytes) => printable character, read from wherever
     * the CHARS system variable points (normally the ROM font).
     *
     * @return array<string, string>
     */
    private function fontMap(Memory $memory): array
    {
        $chars = $memory->peek(self::CHARS) | ($memory->peek(self::CHARS + 1) << 8);
        $map = [];
        for ($code = 32; $code < 128; $code++) {
            $key = '';
            for ($line = 0; $line < 8; $line++) {
                $key .= chr($memory->peek(($chars + $code * 8 + $line) & 0xFFFF));
            }
            $map[$key] = $this->toUtf8($code);
        }

        return $map;
    }

    /** Map a Spectrum character code (32-127) to a display character. */
    private function toUtf8(int $code): string
    {
        return match ($code) {
            96  => "\u{00A3}", // £
            127 => "\u{00A9}", // ©
            default => chr($code),
        };
    }
}
