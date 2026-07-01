<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Memory;

/**
 * The ZX Spectrum 48K address space: 64 KB, flat and un-paged.
 *
 *   0x0000 - 0x3FFF   16 KB ROM  (Sinclair BASIC + system routines, read-only)
 *   0x4000 - 0x57FF    6 KB screen bitmap
 *   0x5800 - 0x5AFF   768 B screen attributes
 *   0x5B00 - 0xFFFF   the rest of the 48 KB RAM
 *
 * Writes into the ROM region are silently ignored, exactly as on real
 * hardware — the ROM chip simply cannot be written. Games rely on this.
 *
 * NOTE ON REPRESENTATION: an SplFixedArray of ints is clear and fast enough
 * to boot. Article 11 (performance) revisits this — a packed binary string is
 * measurably quicker for the tight CPU loop.
 */
final class Memory
{
    public const int ROM_SIZE = 0x4000;   // 16384
    public const int SIZE     = 0x10000;  // 65536

    /** @var \SplFixedArray<int> */
    private \SplFixedArray $bytes;

    public function __construct()
    {
        $this->bytes = new \SplFixedArray(self::SIZE);
        $this->reset();
    }

    /**
     * Clear the 48 KB of RAM to zero. The ROM contents are left untouched —
     * a real reset does not erase the ROM.
     */
    public function reset(): void
    {
        for ($addr = self::ROM_SIZE; $addr < self::SIZE; $addr++) {
            $this->bytes[$addr] = 0;
        }
    }

    /**
     * Load a 16 KB ROM image into 0x0000-0x3FFF, bypassing write protection.
     *
     * @throws \InvalidArgumentException if the image is not exactly 16 KB.
     */
    public function loadRom(string $image): void
    {
        $length = strlen($image);
        if ($length !== self::ROM_SIZE) {
            throw new \InvalidArgumentException(
                sprintf('ROM image must be exactly %d bytes, got %d.', self::ROM_SIZE, $length)
            );
        }

        for ($addr = 0; $addr < self::ROM_SIZE; $addr++) {
            $this->bytes[$addr] = ord($image[$addr]);
        }
    }

    /** Read one byte. The address wraps within the 64 KB space. */
    public function peek(int $addr): int
    {
        return $this->bytes[$addr & 0xFFFF];
    }

    /** Write one byte. Writes into ROM (< 0x4000) are ignored, as on hardware. */
    public function poke(int $addr, int $value): void
    {
        $addr &= 0xFFFF;
        if ($addr < self::ROM_SIZE) {
            return;
        }
        $this->bytes[$addr] = $value & 0xFF;
    }

    /** Read a little-endian 16-bit word (Z80 byte order: low byte first). */
    public function peek16(int $addr): int
    {
        return $this->peek($addr) | ($this->peek($addr + 1) << 8);
    }

    /** Write a little-endian 16-bit word. */
    public function poke16(int $addr, int $value): void
    {
        $this->poke($addr, $value & 0xFF);
        $this->poke($addr + 1, ($value >> 8) & 0xFF);
    }
}
