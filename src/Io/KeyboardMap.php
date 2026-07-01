<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Io;

/**
 * Translates a host character into the set of Spectrum keys to hold down to
 * produce it — the physical keypress(es), not the resulting BASIC token.
 *
 * A capital letter needs CAPS SHIFT; most punctuation is SYM SHIFT plus a key
 * (the red symbols on the Spectrum keyboard). Note that at the start of a BASIC
 * line the ROM is in "keyword" (K) mode, so a single letter key expands to a
 * whole keyword (P -> PRINT); that is the ROM's doing, not ours.
 */
final class KeyboardMap
{
    /** SYM SHIFT symbols: char => the key pressed alongside SYM SHIFT. */
    private const array SYMBOLS = [
        '!' => '1', '@' => '2', '#' => '3', '$' => '4', '%' => '5',
        '&' => '6', "'" => '7', '(' => '8', ')' => '9', '_' => '0',
        '<' => 'R', '>' => 'T', ';' => 'O', '"' => 'P',
        '-' => 'J', '+' => 'K', '=' => 'L',
        ':' => 'Z', '?' => 'C', '/' => 'V', '*' => 'B', ',' => 'N', '.' => 'M',
    ];

    /**
     * The keys to hold to type $char, or an empty array if it cannot be typed.
     *
     * @return list<string>
     */
    public static function translate(string $char): array
    {
        return match (true) {
            $char === "\n", $char === "\r" => [Keyboard::ENTER],
            $char === ' '                  => [Keyboard::SPACE],
            $char === "\x7F", $char === "\x08" => [Keyboard::CAPS_SHIFT, '0'], // DELETE
            $char >= 'a' && $char <= 'z'   => [strtoupper($char)],
            $char >= 'A' && $char <= 'Z'   => [Keyboard::CAPS_SHIFT, $char],
            $char >= '0' && $char <= '9'   => [$char],
            isset(self::SYMBOLS[$char])    => [Keyboard::SYM_SHIFT, self::SYMBOLS[$char]],
            default                        => [],
        };
    }
}
