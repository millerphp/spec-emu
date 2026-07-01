<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Io;

use PhpArch\Spectrum\Machine\Spectrum48;
use PhpArch\Spectrum\Video\TextRenderer;

/**
 * The live interactive session: run the machine in real time, feeding host
 * keystrokes into the matrix and repainting the screen each frame.
 *
 * It renders with the TextRenderer — a 32x24 grid of real characters — so BASIC
 * is crisp and readable in any terminal (the half-block pixel view is for the
 * authentic screenshot in --boot and, later, games). The alternate screen
 * buffer keeps the shell scrollback clean, and homing the cursor before each
 * repaint updates the picture in place. The loop paces itself to 50 Hz.
 */
final class Console
{
    private const int FRAME_MICROS = 20_000; // 1/50 s
    private const string QUIT = "\x03";       // Ctrl-C (raw mode delivers it as a byte)

    /** @var resource */
    private $output;

    /** The last frame written, so we can skip repainting an unchanged screen. */
    private string $lastFrame = '';

    /**
     * @param resource|null $output Where the screen is written (default STDOUT);
     *   injectable so the loop can be exercised headlessly.
     */
    public function __construct(
        private readonly Spectrum48 $spectrum,
        private readonly TextRenderer $screen,
        private readonly RawTerminal $terminal,
        $output = null,
    ) {
        $this->output = $output ?? STDOUT;
    }

    /**
     * Run the loop. With $maxFrames = 0 it runs until the user quits (Ctrl-C);
     * a positive value stops after that many frames (used for headless tests).
     */
    public function run(int $maxFrames = 0): void
    {
        $pump = new InputPump($this->spectrum->keyboard);
        $this->terminal->enableRawMode();
        $this->enterScreen();

        try {
            $quit = false;
            for ($frame = 0; !$quit && ($maxFrames === 0 || $frame < $maxFrames); $frame++) {
                $startedAt = hrtime(true);

                $bytes = $this->terminal->readBytes();
                if (str_contains($bytes, self::QUIT)) {
                    $quit = true;
                    $bytes = str_replace(self::QUIT, '', $bytes);
                }
                $pump->feed($bytes);
                $pump->tick();

                $this->spectrum->runFrame();
                $this->paint();

                $this->pace($startedAt);
            }
        } finally {
            $this->leaveScreen();
        }
    }

    private function paint(): void
    {
        // Home the cursor and overwrite in place; only write when the picture
        // changed, so an idle prompt does not flicker.
        $frame = "\e[H" . $this->screen->render($this->spectrum->memory, $this->spectrum->romFrameCounter())
            . "\e[2m Ctrl-C to quit \e[0m";
        if ($frame !== $this->lastFrame) {
            $this->lastFrame = $frame;
            fwrite($this->output, $frame);
        }
    }

    private function pace(int $startedAt): void
    {
        $elapsedMicros = (int) ((hrtime(true) - $startedAt) / 1_000);
        $remaining = self::FRAME_MICROS - $elapsedMicros;
        if ($remaining > 0) {
            usleep($remaining);
        }
    }

    private function enterScreen(): void
    {
        fwrite($this->output, "\e[?1049h\e[?25l\e[2J"); // alt buffer, hide cursor, clear
    }

    private function leaveScreen(): void
    {
        fwrite($this->output, "\e[?25h\e[?1049l");       // show cursor, restore buffer
        $this->terminal->restore();
    }
}
