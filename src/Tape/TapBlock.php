<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tape;

/**
 * One block from a .TAP file: a flag byte (0x00 = header, 0xFF = data) and the
 * payload between the flag and the trailing XOR checksum.
 */
final readonly class TapBlock
{
    public function __construct(
        public int $flag,
        public string $data,
    ) {}

    public function isHeader(): bool
    {
        return $this->flag === 0x00;
    }

    public function length(): int
    {
        return strlen($this->data);
    }
}
