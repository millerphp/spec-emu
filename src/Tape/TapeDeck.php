<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tape;

/**
 * A loaded .TAP tape: a sequence of blocks with a play position.
 *
 * The .TAP format is delightfully simple — a stream of blocks, each a 16-bit
 * little-endian length followed by that many bytes: a flag byte, the data, and
 * a one-byte XOR checksum of everything before it.
 */
final class TapeDeck
{
    /** @var list<TapBlock> */
    private array $blocks;

    private int $position = 0;

    /** @param list<TapBlock> $blocks */
    public function __construct(array $blocks)
    {
        $this->blocks = $blocks;
    }

    public static function fromFile(string $path): self
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new \RuntimeException("Cannot read tape file: {$path}");
        }

        return self::fromString($bytes);
    }

    public static function fromString(string $bytes): self
    {
        $blocks = [];
        $offset = 0;
        $total = strlen($bytes);

        while ($offset + 2 <= $total) {
            $length = ord($bytes[$offset]) | (ord($bytes[$offset + 1]) << 8);
            $offset += 2;
            if ($length < 2 || $offset + $length > $total) {
                break; // truncated / malformed tail
            }

            $block = substr($bytes, $offset, $length);
            $offset += $length;

            $blocks[] = new TapBlock(
                flag: ord($block[0]),
                data: substr($block, 1, $length - 2), // drop flag and checksum
            );
        }

        return new self($blocks);
    }

    /** Return the next block and advance, or null at the end of the tape. */
    public function nextBlock(): ?TapBlock
    {
        return $this->blocks[$this->position++] ?? null;
    }

    public function rewind(): void
    {
        $this->position = 0;
    }

    public function atEnd(): bool
    {
        return $this->position >= count($this->blocks);
    }

    public function count(): int
    {
        return count($this->blocks);
    }
}
