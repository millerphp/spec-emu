<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Machine;

use PhpArch\Spectrum\Cpu\Z80;
use PhpArch\Spectrum\Io\Keyboard;
use PhpArch\Spectrum\Memory\Memory;
use PhpArch\Spectrum\Ula\Ula;
use PhpArch\Spectrum\Video\TerminalRenderer;

/**
 * The ZX Spectrum 48K as a whole — the object that wires the components
 * together and, eventually (Article 7), runs the emulation loop:
 *
 *     while (running):
 *         run the CPU for one 69888-T-state frame
 *         raise the 50 Hz interrupt
 *         render the display, poll the keyboard
 *
 * For Article 1 it does the honest minimum: assemble the parts and load a ROM.
 */
final class Spectrum48
{
    public readonly Memory $memory;
    public readonly Z80 $cpu;
    public readonly Ula $ula;
    public readonly TerminalRenderer $video;
    public readonly Keyboard $keyboard;

    private ?string $romSha1 = null;

    public function __construct()
    {
        $this->memory   = new Memory();
        $this->cpu      = new Z80($this->memory);
        $this->ula      = new Ula();
        $this->video    = new TerminalRenderer();
        $this->keyboard = new Keyboard();
    }

    /**
     * Load a 16 KB ROM image from disk into the memory map.
     *
     * @throws \RuntimeException if the file cannot be read.
     */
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
    }

    /** SHA-1 of the loaded ROM image, or null if none is loaded yet. */
    public function romSha1(): ?string
    {
        return $this->romSha1;
    }
}
