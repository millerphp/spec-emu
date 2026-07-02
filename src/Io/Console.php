<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Io;

use PhpArch\Spectrum\Machine\Spectrum48;
use PhpArch\Spectrum\Snapshot\SnaSnapshot;
use PhpArch\Spectrum\Sound\AudioPlayer;

/**
 * The live interactive session: run the machine in real time, feeding host
 * keystrokes into the matrix, repainting the screen and (optionally) streaming
 * the beeper to your speakers each frame.
 *
 * How to draw the screen is injected as a closure, so the same loop drives both
 * BASIC (readable text, `--run`) and games (the pixel view, `--play`). The
 * alternate screen buffer keeps the shell scrollback clean, and homing the
 * cursor before each repaint updates the picture in place.
 *
 * Pacing: a wall clock keeps us at 50 Hz (see {@see pace()}) — every frame we
 * sleep off whatever time is left in the 20 ms budget. Audio is streamed
 * best-effort and never blocks the loop, so a busy sound device can glitch the
 * sound but can't freeze the picture or the keyboard.
 */
final class Console
{
    private const int FRAME_MICROS = 20_000; // 1/50 s
    private const string QUIT = "\x03";       // Ctrl-C  (raw mode gives it as a byte)
    private const string SAVE = "\x13";       // Ctrl-S  save state
    private const string LOAD = "\x0C";       // Ctrl-L  load state

    /** @var resource */
    private $output;

    private string $lastFrame = '';
    private string $status;
    private int $statusFrames = 0;

    /**
     * @param \Closure(): string $renderScreen Produces the screen body to paint.
     * @param resource|null      $output       Defaults to STDOUT; injectable for tests.
     */
    public function __construct(
        private readonly Spectrum48 $spectrum,
        private readonly \Closure $renderScreen,
        private readonly RawTerminal $terminal,
        private readonly ?AudioPlayer $audio = null,
        $output = null,
        private readonly string $quicksavePath = 'quicksave.sna',
    ) {
        $this->output = $output ?? STDOUT;
        $this->status = $this->defaultStatus();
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

        $audio = $this->audio;
        if ($audio !== null && $audio->open()) {
            $this->spectrum->captureAudio(static fn (array $samples) => $audio->write($samples));
        }

        try {
            $quit = false;
            for ($frame = 0; !$quit && ($maxFrames === 0 || $frame < $maxFrames); $frame++) {
                $startedAt = hrtime(true);

                $bytes = $this->terminal->readBytes();
                if (str_contains($bytes, self::QUIT)) {
                    $quit = true;
                }
                if (str_contains($bytes, self::SAVE)) {
                    $this->saveState();
                }
                if (str_contains($bytes, self::LOAD)) {
                    $this->loadState();
                }
                $bytes = str_replace([self::QUIT, self::SAVE, self::LOAD], '', $bytes);
                $pump->feed($bytes);
                $pump->tick();

                $this->spectrum->runFrame();
                $this->paint();
                $this->pace($startedAt); // wall-clock 50 Hz; audio never blocks us
            }
        } finally {
            if ($this->audio !== null) {
                $this->spectrum->captureAudio(null);
                $this->audio->close();
            }
            $this->leaveScreen();
        }
    }

    private function paint(): void
    {
        if ($this->statusFrames > 0 && --$this->statusFrames === 0) {
            $this->status = $this->defaultStatus();
        }

        // Home the cursor and overwrite in place; only write when the picture
        // changed, so a still screen does not flicker.
        $frame = "\e[H" . ($this->renderScreen)() . "\e[2m " . $this->status . " \e[0m";
        if ($frame !== $this->lastFrame) {
            $this->lastFrame = $frame;
            fwrite($this->output, $frame);
        }
    }

    private function saveState(): void
    {
        file_put_contents($this->quicksavePath, SnaSnapshot::save($this->spectrum));
        $this->flash('Saved ' . $this->quicksavePath);
    }

    private function loadState(): void
    {
        $data = @file_get_contents($this->quicksavePath);
        if ($data === false) {
            $this->flash('No quicksave at ' . $this->quicksavePath);
            return;
        }
        try {
            SnaSnapshot::load($this->spectrum, $data);
            $this->flash('Loaded ' . $this->quicksavePath);
        } catch (\Throwable $e) {
            $this->flash('Load failed: ' . $e->getMessage());
        }
    }

    private function flash(string $message): void
    {
        $this->status = $message;
        $this->statusFrames = 100; // ~2 seconds
    }

    private function defaultStatus(): string
    {
        return 'Ctrl-C quit  Ctrl-S save  Ctrl-L load';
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
