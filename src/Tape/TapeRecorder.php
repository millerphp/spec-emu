<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tape;

/**
 * Collects the blocks a running program SAVEs, so they can be written out as a
 * .TAP file — the "write" half of the tape's read/write data capability.
 */
final class TapeRecorder
{
    /** @var list<array{int, string}> [flag, data] blocks in save order. */
    private array $blocks = [];

    public function record(int $flag, string $data): void
    {
        $this->blocks[] = [$flag, $data];
    }

    public function blockCount(): int
    {
        return count($this->blocks);
    }

    /** The recorded blocks as .TAP bytes. */
    public function toTap(): string
    {
        return TapeWriter::tape($this->blocks);
    }
}
