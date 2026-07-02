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
 * REPRESENTATION: an SplFixedArray of ints. Article 11 (performance) tried a
 * packed binary string instead, expecting it to be faster — but ord()/chr() on
 * every access made it ~15% slower without the JIT (about the same with it),
 * for half the memory. SplFixedArray wins on speed, so it stays. Measure, don't
 * assume.
 */
final class Memory
{
    public const int ROM_SIZE = 0x4000;   // 16384
    public const int SIZE     = 0x10000;  // 65536

    /** @var \SplFixedArray<int> */
    private \SplFixedArray $bytes;

    /**
     * @param bool $protectRom When true (the real Spectrum), writes below
     *   0x4000 are ignored. Set false for an all-RAM 64 KB space — needed to
     *   run CP/M-style programs (e.g. the Z80 conformance test ROMs) that put
     *   their stack and data in low memory.
     */
    public function __construct(private readonly bool $protectRom = true)
    {
        $this->bytes = new \SplFixedArray(self::SIZE);
        // Zero the ROM region once so peek() never returns null before a ROM is
        // loaded; reset() keeps the RAM cleared (and leaves the ROM intact).
        for ($addr = 0; $addr < self::ROM_SIZE; $addr++) {
            $this->bytes[$addr] = 0;
        }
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

    /**
     * Load raw bytes at an address, bypassing ROM write-protection. This is a
     * loader — for snapshots, test programs and the like — not a CPU write, so
     * unlike poke() it can populate the ROM region too. Bytes wrap at 64 KB.
     */
    public function load(int $addr, string $bytes): void
    {
        $addr &= 0xFFFF;
        $length = strlen($bytes);
        for ($i = 0; $i < $length; $i++) {
            $this->bytes[($addr + $i) & 0xFFFF] = ord($bytes[$i]);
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
        if ($this->protectRom && $addr < self::ROM_SIZE) {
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
