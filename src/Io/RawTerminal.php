<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Io;

/**
 * Puts the controlling terminal into raw, non-blocking mode so the emulator can
 * read individual keystrokes as they happen — no line buffering, no echo — and
 * restores the terminal afterwards.
 *
 * The scripted Typist (--type) does not need this; the live interactive loop in
 * Article 7 does, polling readBytes() each frame and feeding what it finds to a
 * Typist-style translator.
 */
final class RawTerminal
{
    private ?string $savedSettings = null;

    /** Switch to raw mode: no canonical line editing, no echo, non-blocking. */
    public function enableRawMode(): void
    {
        // Non-blocking reads always, so the loop never stalls waiting on input.
        stream_set_blocking(STDIN, false);
        if (!self::isInteractive()) {
            return;
        }
        $this->savedSettings = trim((string) shell_exec('stty -g 2>/dev/null'));
        shell_exec('stty -icanon -echo min 0 time 0 2>/dev/null');
    }

    /** Restore the terminal to how we found it. Safe to call more than once. */
    public function restore(): void
    {
        if ($this->savedSettings !== null && $this->savedSettings !== '') {
            shell_exec('stty ' . $this->savedSettings . ' 2>/dev/null');
            $this->savedSettings = null;
        }
    }

    /** Read whatever bytes are waiting (may be empty). */
    public function readBytes(int $max = 256): string
    {
        $data = fread(STDIN, $max);

        return $data === false ? '' : $data;
    }

    private static function isInteractive(): bool
    {
        return defined('STDIN') && stream_isatty(STDIN);
    }
}
