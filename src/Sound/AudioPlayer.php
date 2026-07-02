<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Sound;

/**
 * Streams the beeper's PCM to the system's audio in real time by piping raw
 * 16-bit samples into a player process (PipeWire's pw-cat, PulseAudio's paplay,
 * or ALSA's aplay).
 *
 * Writes are NON-blocking. The caller (the live loop) is already paced to 50 Hz
 * by a wall clock, so it hands us one frame's worth of samples every ~20 ms —
 * the same rate the player consumes them. We write what the pipe will take and
 * carry a small remainder to the next frame; if the player stalls (a busy audio
 * device) the backlog is capped and dropped rather than blocking the emulator.
 * A blocking pipe here would freeze the whole machine — no repaint, no keys, no
 * sound — the instant the device hiccuped, so robustness beats zero-drift audio.
 */
final class AudioPlayer
{
    /** Player command lines that read raw s16le mono @ 44.1 kHz from stdin. */
    private const array PLAYERS = [
        'pw-cat' => 'pw-cat --playback --rate 44100 --channels 1 --format s16 --latency 40ms -',
        'paplay' => 'paplay --raw --format=s16le --rate=44100 --channels=1 --latency-msec=40',
        'aplay'  => 'aplay -q -f S16_LE -r 44100 -c 1',
    ];

    /**
     * Cap on un-sent audio (bytes). ~4 frames at 44.1 kHz mono s16. Past this
     * the player is not keeping up, so we drop the backlog to stay near real
     * time instead of lagging further and further behind.
     */
    private const int MAX_BACKLOG = 8192;

    /** @var resource|null */
    private $process = null;
    /** @var resource|null */
    private $pipe = null;

    /** Bytes accepted for playback but not yet written to the pipe. */
    private string $backlog = '';

    public static function isAvailable(): bool
    {
        return self::command() !== null;
    }

    /** Start the player. Returns false if none is available or it won't start. */
    public function open(): bool
    {
        $command = self::command();
        if ($command === null) {
            return false;
        }

        $descriptors = [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        $process = proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return false;
        }

        $this->process = $process;
        $this->pipe = $pipes[0];
        stream_set_blocking($this->pipe, false); // never let a stalled player freeze the loop

        return true;
    }

    /** @param list<int> $samples signed 16-bit mono */
    public function write(array $samples): void
    {
        if ($this->pipe === null) {
            return;
        }

        $this->backlog .= pack('v*', ...array_map(static fn (int $s): int => $s & 0xFFFF, $samples));

        $written = @fwrite($this->pipe, $this->backlog);
        if ($written === false) {
            return; // player went away; keep the backlog and try again next frame
        }
        $this->backlog = substr($this->backlog, $written);

        // Player can't keep up — drop the oldest backlog, staying 16-bit aligned.
        if (strlen($this->backlog) > self::MAX_BACKLOG) {
            $drop = strlen($this->backlog) - self::MAX_BACKLOG;
            $this->backlog = substr($this->backlog, $drop + ($drop & 1));
        }
    }

    public function close(): void
    {
        if ($this->pipe !== null) {
            @fclose($this->pipe);
            $this->pipe = null;
        }
        if ($this->process !== null) {
            @proc_close($this->process);
            $this->process = null;
        }
    }

    private static function command(): ?string
    {
        foreach (self::PLAYERS as $name => $command) {
            if (trim((string) @shell_exec('command -v ' . $name . ' 2>/dev/null')) !== '') {
                return $command;
            }
        }

        return null;
    }
}
