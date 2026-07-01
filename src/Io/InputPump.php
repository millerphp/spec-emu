<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Io;

/**
 * Feeds live host keystrokes into the key matrix, one frame at a time.
 *
 * A raw terminal only gives us key-*down* bytes (repeats included) — there is
 * no key-up event. So each incoming character becomes a short pulse: press the
 * key(s), hold for a few frames so the 50 Hz ROM scan sees them, release, then
 * a brief gap before the next character. Characters queue up and are played out
 * one at a time, which is exactly how you type at a BASIC prompt.
 *
 * Unlike the Typist (which drives frames itself for scripted input), the pump
 * advances one step per call to tick(), so it slots into a real-time loop.
 */
final class InputPump
{
    /** @var list<list<string>> Queued keypresses, one entry per character. */
    private array $queue = [];

    /** @var list<string> Key labels currently held down. */
    private array $held = [];

    private int $holdRemaining = 0;
    private int $gapRemaining = 0;

    public function __construct(
        private readonly Keyboard $keyboard,
        private readonly int $holdFrames = 3,
        private readonly int $gapFrames = 6,
    ) {}

    /** Queue whatever the terminal handed us (control/escape bytes are dropped). */
    public function feed(string $bytes): void
    {
        $bytes = $this->stripEscapes($bytes);
        $length = strlen($bytes);
        for ($i = 0; $i < $length; $i++) {
            $labels = KeyboardMap::translate($bytes[$i]);
            if ($labels !== []) {
                $this->queue[] = $labels;
            }
        }
    }

    /** Advance the press/hold/release state machine by one frame. */
    public function tick(): void
    {
        if ($this->held !== []) {
            if (--$this->holdRemaining <= 0) {
                foreach ($this->held as $label) {
                    $this->keyboard->release($label);
                }
                $this->held = [];
                $this->gapRemaining = $this->gapFrames;
            }
            return;
        }

        if ($this->gapRemaining > 0) {
            $this->gapRemaining--;
            return;
        }

        $labels = array_shift($this->queue);
        if ($labels !== null) {
            foreach ($labels as $label) {
                $this->keyboard->press($label);
            }
            $this->held = $labels;
            $this->holdRemaining = $this->holdFrames;
        }
    }

    /** True while there is input still being played out. */
    public function busy(): bool
    {
        return $this->queue !== [] || $this->held !== [];
    }

    private function stripEscapes(string $bytes): string
    {
        // Drop CSI sequences (arrow keys etc.) and lone ESC — arrow-to-cursor
        // key mapping is a straightforward later addition.
        return preg_replace('/\x1B\[[0-9;]*[A-Za-z~]|\x1B/', '', $bytes) ?? '';
    }
}
