<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tape;

/**
 * Builds .TAP bytes from blocks: each becomes a 16-bit little-endian length,
 * the flag, the data, and the XOR checksum the format requires. Used to make
 * test tapes now, and to SAVE to tape in Article 10.
 */
final class TapeWriter
{
    /** @param list<array{int, string}> $blocks list of [flag, data] */
    public static function tape(array $blocks): string
    {
        $out = '';
        foreach ($blocks as [$flag, $data]) {
            $out .= self::block($flag, $data);
        }

        return $out;
    }

    public static function block(int $flag, string $data): string
    {
        $body = chr($flag & 0xFF) . $data;

        $checksum = 0;
        for ($i = 0, $n = strlen($body); $i < $n; $i++) {
            $checksum ^= ord($body[$i]);
        }
        $body .= chr($checksum);

        return pack('v', strlen($body)) . $body;
    }
}
