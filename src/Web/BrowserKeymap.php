<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Web;

use PhpArch\Spectrum\Io\Keyboard;

/**
 * Translates a browser KeyboardEvent.code into the Spectrum key label(s) to
 * press or release. Using .code (physical keys: KeyW, Digit1, ArrowLeft…) makes
 * the mapping layout-independent — right for gameplay. Some host keys map to a
 * combination: the cursor keys are CAPS SHIFT + a digit on real hardware.
 */
final class BrowserKeymap
{
    /** @var array<string, list<string>> event.code -> Spectrum key labels */
    private const array MAP = [
        'Enter'        => [Keyboard::ENTER],
        'Space'        => [Keyboard::SPACE],
        'ShiftLeft'    => [Keyboard::CAPS_SHIFT],
        'ShiftRight'   => [Keyboard::CAPS_SHIFT],
        'ControlLeft'  => [Keyboard::SYM_SHIFT],
        'ControlRight' => [Keyboard::SYM_SHIFT],
        'AltLeft'      => [Keyboard::SYM_SHIFT],
        'Backspace'    => [Keyboard::CAPS_SHIFT, '0'], // DELETE
        'ArrowLeft'    => [Keyboard::CAPS_SHIFT, '5'],
        'ArrowDown'    => [Keyboard::CAPS_SHIFT, '6'],
        'ArrowUp'      => [Keyboard::CAPS_SHIFT, '7'],
        'ArrowRight'   => [Keyboard::CAPS_SHIFT, '8'],
    ];

    /**
     * The Spectrum key labels for a browser key code, or [] if unmapped.
     *
     * @return list<string>
     */
    public static function labels(string $code): array
    {
        if (isset(self::MAP[$code])) {
            return self::MAP[$code];
        }
        if (preg_match('/^Key([A-Z])$/', $code, $m) === 1) {
            return [$m[1]];
        }
        if (preg_match('/^Digit([0-9])$/', $code, $m) === 1) {
            return [$m[1]];
        }

        return [];
    }
}
