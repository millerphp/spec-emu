<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Machine;

use PhpArch\Spectrum\Cpu\Z80;
use PhpArch\Spectrum\Io\Keyboard;
use PhpArch\Spectrum\Memory\Memory;
use PhpArch\Spectrum\Sound\Beeper;
use PhpArch\Spectrum\Tape\TapeDeck;
use PhpArch\Spectrum\Tape\TapeLoader;
use PhpArch\Spectrum\Tape\TapeRecorder;
use PhpArch\Spectrum\Tape\TapeSaver;
use PhpArch\Spectrum\Ula\Ula;
use PhpArch\Spectrum\Video\TerminalRenderer;

/**
 * The ZX Spectrum 48K as a whole — it wires the components together and runs
 * the emulation, one frame at a time:
 *
 *     while (running):
 *         assert the 50 Hz interrupt
 *         run the CPU for one 69888-T-state frame
 *         (render the display, poll the keyboard — Articles 5-6)
 *
 * As of Article 4 the machine can boot the real ROM: the CPU services the
 * ULA's interrupt, so the ROM's 50 Hz FRAMES counter ticks and it reaches the
 * BASIC main loop — we just can't see the screen yet.
 */
final class Spectrum48
{
    /** Address of the ROM's 3-byte FRAMES counter (interrupts since boot). */
    public const int SYSVAR_FRAMES = 0x5C78;

    public readonly Memory $memory;
    public readonly Z80 $cpu;
    public readonly Ula $ula;
    public readonly TerminalRenderer $video;
    public readonly Keyboard $keyboard;
    public readonly Beeper $beeper;

    /** Frames emulated since the last reset. */
    public int $frames = 0;

    private ?string $romSha1 = null;

    /** @var (callable(list<int>): void)|null Receives each frame's audio. */
    private $audioSink = null;

    public function __construct()
    {
        $this->memory   = new Memory();
        $this->cpu      = new Z80($this->memory);
        $this->keyboard = new Keyboard();
        $this->ula      = new Ula($this->keyboard);
        $this->video    = new TerminalRenderer();
        $this->beeper   = new Beeper();

        // The ULA is the machine's I/O bus and the source of memory contention.
        $this->cpu->setIoHandlers(
            fn (int $port): int => $this->ula->readPort($port),
            fn (int $port, int $value): null => $this->doWritePort($port, $value),
        );
        $this->cpu->setContentionHandler(fn (int $t): int => $this->ula->contention($t));
    }

    public function loadRomFile(string $path): void
    {
        $image = @file_get_contents($path);
        if ($image === false) {
            throw new \RuntimeException("Cannot read ROM file: {$path}");
        }

        $this->memory->loadRom($image);      // validates the 16 KB size
        $this->romSha1 = sha1($image);
    }

    public function reset(): void
    {
        $this->memory->reset();
        $this->cpu->reset();
        $this->beeper->reset();
        $this->frames = 0;
    }

    /**
     * Capture beeper audio: $sink is handed each frame's PCM samples. Pass null
     * to stop capturing (the default — no sound overhead unless asked for).
     *
     * @param (callable(list<int>): void)|null $sink
     */
    public function captureAudio(?callable $sink): void
    {
        $this->audioSink = $sink;
    }

    /**
     * Emulate exactly one 50 Hz frame: assert the interrupt at the top of the
     * frame, run the CPU until the frame's T-states are used up, then carry the
     * overshoot into the next frame so timing stays exact over the long run.
     */
    public function runFrame(): void
    {
        $this->cpu->interruptPending = true;

        while ($this->cpu->tStates < Ula::TSTATES_PER_FRAME) {
            $this->cpu->step();
        }

        if ($this->audioSink !== null) {
            ($this->audioSink)($this->beeper->drainFrame());
        }

        $this->cpu->tStates -= Ula::TSTATES_PER_FRAME;
        $this->frames++;
    }

    /**
     * Insert a tape and enable instant loading: a trap on the ROM's LD-BYTES
     * routine satisfies each LOAD from the tape directly.
     */
    public function insertTape(TapeDeck $deck): void
    {
        $loader = new TapeLoader($this->cpu, $this->memory, $deck);
        $this->cpu->setTrap(TapeLoader::LD_BYTES, $loader->load(...));
    }

    /**
     * Record SAVEs to a tape: a trap on the ROM's SA-BYTES routine captures
     * each saved block. Read them back with $recorder->toTap().
     */
    public function recordTape(TapeRecorder $recorder): void
    {
        $saver = new TapeSaver($this->cpu, $this->memory, $recorder);
        $this->cpu->setTrap(TapeSaver::SA_BYTES, $saver->save(...));
    }

    /** Value of the ROM's FRAMES counter — proof the interrupt is being served. */
    public function romFrameCounter(): int
    {
        return $this->memory->peek(self::SYSVAR_FRAMES)
            | ($this->memory->peek(self::SYSVAR_FRAMES + 1) << 8)
            | ($this->memory->peek(self::SYSVAR_FRAMES + 2) << 16);
    }

    public function romSha1(): ?string
    {
        return $this->romSha1;
    }

    private function doWritePort(int $port, int $value): null
    {
        $this->ula->writePort($port, $value);
        if ($this->audioSink !== null && ($port & 0x01) === 0) {
            $this->beeper->write(($value >> 4) & 1, $this->cpu->tStates);
        }
        return null;
    }
}
