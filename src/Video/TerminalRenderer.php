<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Video;

/**
 * Renders the 256x192 Spectrum display into a terminal using truecolor
 * (24-bit ANSI) and the Unicode upper-half-block glyph "▀": the glyph's
 * foreground colour is the top pixel, its background colour the bottom pixel,
 * so one character cell shows two vertically-stacked pixels — 256x96 cells.
 *
 * Built in Article 5. It will hold the 15-colour Spectrum palette (8 colours
 * x normal/bright, with black shared) and translate screen + attribute RAM,
 * FLASH state and border colour into a frame of ANSI escapes.
 */
final class TerminalRenderer
{
    public const int WIDTH  = 256;
    public const int HEIGHT = 192;
}
