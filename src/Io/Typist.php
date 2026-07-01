<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Io;

/**
 * Types a string into a running machine by driving the key matrix over time.
 *
 * The ROM only scans the keyboard once per 50 Hz interrupt and debounces, so a
 * key must be *held* across a few frames to register, and *released* (with a
 * gap long enough for the ROM to debounce) before the next key — otherwise two
 * identical keys in a row (e.g. the "" in LOAD "") merge into one. The Typist
 * reproduces that press/hold/release/gap rhythm.
 *
 * It is decoupled from the machine: it presses keys on a Keyboard and calls a
 * supplied "advance one frame" callback, so it works for both scripted input
 * (--type) and, later, the live interactive loop.
 */
final class Typist
{
    /** @var \Closure(): void */
    private \Closure $runFrame;

    public function __construct(
        private readonly Keyboard $keyboard,
        callable $runFrame,
        private readonly int $holdFrames = 3,
        private readonly int $gapFrames = 6,
    ) {
        $this->runFrame = $runFrame(...);
    }

    public function type(string $text): void
    {
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $labels = KeyboardMap::translate($text[$i]);
            if ($labels === []) {
                continue;
            }

            foreach ($labels as $label) {
                $this->keyboard->press($label);
            }
            $this->advance($this->holdFrames);

            $this->keyboard->releaseAll();
            $this->advance($this->gapFrames);
        }
    }

    private function advance(int $frames): void
    {
        for ($i = 0; $i < $frames; $i++) {
            ($this->runFrame)();
        }
    }
}
