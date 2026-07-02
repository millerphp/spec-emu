<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Snapshot;

use PhpArch\Spectrum\Machine\Spectrum48;

/**
 * The .SNA snapshot format (48K): a 27-byte register header followed by the
 * full 48 KB of RAM (0x4000-0xFFFF). It captures the whole machine state, so
 * loading one drops you straight into a running game.
 *
 * Its one quirk: the program counter is not in the header. On save the emulator
 * pushes PC onto the stack; on load you restore SP and then "RETN" — pop PC
 * back off. We do exactly that.
 *
 * Header layout (all words little-endian):
 *   0  I   1 HL' 3 DE' 5 BC' 7 AF'   9 HL 11 DE 13 BC 15 IY 17 IX
 *   19 interrupt (bit 2 = IFF2)   20 R   21 AF   23 SP   25 IM   26 border
 */
final class SnaSnapshot
{
    private const int HEADER = 27;
    private const int RAM = 0xC000; // 49152

    public static function load(Spectrum48 $machine, string $bytes): void
    {
        if (strlen($bytes) !== self::HEADER + self::RAM) {
            throw new \InvalidArgumentException(
                sprintf('Not a 48K .SNA: expected %d bytes, got %d.', self::HEADER + self::RAM, strlen($bytes)),
            );
        }

        $cpu = $machine->cpu;
        $word = static fn (int $offset): int => ord($bytes[$offset]) | (ord($bytes[$offset + 1]) << 8);

        $cpu->i = ord($bytes[0]);
        [$cpu->h_, $cpu->l_] = self::split($word(1));
        [$cpu->d_, $cpu->e_] = self::split($word(3));
        [$cpu->b_, $cpu->c_] = self::split($word(5));
        [$cpu->a_, $cpu->f_] = self::split($word(7));
        $cpu->setHl($word(9));
        $cpu->setDe($word(11));
        $cpu->setBc($word(13));
        $cpu->iy = $word(15);
        $cpu->ix = $word(17);
        $cpu->iff1 = $cpu->iff2 = (ord($bytes[19]) & 0x04) !== 0;
        $cpu->r = ord($bytes[20]);
        $cpu->setAf($word(21));
        $cpu->sp = $word(23);
        $cpu->interruptMode = ord($bytes[25]);
        $machine->ula->borderColour = ord($bytes[26]) & 0x07;

        $machine->memory->load(0x4000, substr($bytes, self::HEADER));

        // RETN: pull PC off the stack.
        $sp = $cpu->sp;
        $cpu->pc = $machine->memory->peek($sp) | ($machine->memory->peek(($sp + 1) & 0xFFFF) << 8);
        $cpu->sp = ($sp + 2) & 0xFFFF;
    }

    public static function save(Spectrum48 $machine): string
    {
        $cpu = $machine->cpu;
        $memory = $machine->memory;

        // Snapshot the RAM, then overlay PC pushed just below SP (without
        // disturbing the live machine).
        $ram = '';
        for ($addr = 0x4000; $addr <= 0xFFFF; $addr++) {
            $ram .= chr($memory->peek($addr));
        }
        $sp = ($cpu->sp - 2) & 0xFFFF;
        if ($sp >= 0x4000) {
            $ram[$sp - 0x4000] = chr($cpu->pc & 0xFF);
            $ram[(($sp + 1) & 0xFFFF) - 0x4000] = chr(($cpu->pc >> 8) & 0xFF);
        }

        return chr($cpu->i)
            . pack('v', ($cpu->h_ << 8) | $cpu->l_)
            . pack('v', ($cpu->d_ << 8) | $cpu->e_)
            . pack('v', ($cpu->b_ << 8) | $cpu->c_)
            . pack('v', ($cpu->a_ << 8) | $cpu->f_)
            . pack('v', $cpu->hl())
            . pack('v', $cpu->de())
            . pack('v', $cpu->bc())
            . pack('v', $cpu->iy)
            . pack('v', $cpu->ix)
            . chr($cpu->iff2 ? 0x04 : 0x00)
            . chr($cpu->r & 0xFF)
            . pack('v', $cpu->af())
            . pack('v', $sp)
            . chr($cpu->interruptMode)
            . chr($machine->ula->borderColour & 0x07)
            . $ram;
    }

    /** @return array{int,int} [high, low] */
    private static function split(int $word): array
    {
        return [($word >> 8) & 0xFF, $word & 0xFF];
    }
}
