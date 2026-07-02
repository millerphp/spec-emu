<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Debug;

use PhpArch\Spectrum\Memory\Memory;

/**
 * A Z80 disassembler — the inverse of the CPU's decoder, turning bytes back
 * into mnemonics for the debugger. It uses the same x/y/z bit-field scheme as
 * the decoder (see the Z80 class), so the two read as mirror images.
 *
 * It covers the documented instruction set plus the CB, ED and DD/FD prefixes;
 * anything it doesn't recognise falls back to a "DB $xx" byte so the address
 * still advances correctly.
 */
final class Disassembler
{
    private const array R = ['B', 'C', 'D', 'E', 'H', 'L', '(HL)', 'A'];
    private const array RP = ['BC', 'DE', 'HL', 'SP'];
    private const array RP2 = ['BC', 'DE', 'HL', 'AF'];
    private const array CC = ['NZ', 'Z', 'NC', 'C', 'PO', 'PE', 'P', 'M'];
    private const array ALU = ['ADD A,', 'ADC A,', 'SUB ', 'SBC A,', 'AND ', 'XOR ', 'OR ', 'CP '];
    private const array ROT = ['RLC ', 'RRC ', 'RL ', 'RR ', 'SLA ', 'SRA ', 'SLL ', 'SRL '];
    private const array ACC = ['RLCA', 'RRCA', 'RLA', 'RRA', 'DAA', 'CPL', 'SCF', 'CCF'];
    private const array IM = [0, 0, 1, 2, 0, 0, 1, 2];

    private Memory $memory;
    private int $pc;

    /**
     * Disassemble one instruction at $address.
     *
     * @return array{string, int} the mnemonic and its length in bytes
     */
    public function disassemble(Memory $memory, int $address): array
    {
        $this->memory = $memory;
        $this->pc = $address;

        $op = $this->fetch();
        $text = match ($op) {
            0xCB => $this->cb(),
            0xED => $this->ed(),
            0xDD => $this->indexed('IX'),
            0xFD => $this->indexed('IY'),
            default => $this->main($op),
        };

        return [$text, ($this->pc - $address) & 0xFFFF];
    }

    private function fetch(): int
    {
        $byte = $this->memory->peek($this->pc & 0xFFFF);
        $this->pc = ($this->pc + 1) & 0xFFFF;

        return $byte;
    }

    private function byte(): string
    {
        return sprintf('$%02X', $this->fetch());
    }

    private function word(): string
    {
        return sprintf('$%04X', $this->fetch() | ($this->fetch() << 8));
    }

    private function relative(): string
    {
        $d = $this->fetch();
        $offset = $d < 0x80 ? $d : $d - 0x100;

        return sprintf('$%04X', ($this->pc + $offset) & 0xFFFF);
    }

    private function main(int $op): string
    {
        $x = $op >> 6;
        $y = ($op >> 3) & 0x07;
        $z = $op & 0x07;
        $p = $y >> 1;
        $q = $y & 0x01;

        return match ($x) {
            0 => $this->x0($y, $z, $p, $q),
            1 => ($y === 6 && $z === 6) ? 'HALT' : 'LD ' . self::R[$y] . ',' . self::R[$z],
            2 => self::ALU[$y] . self::R[$z],
            3 => $this->x3($y, $z, $p, $q),
            default => sprintf('DB $%02X', $op),
        };
    }

    private function x0(int $y, int $z, int $p, int $q): string
    {
        return match ($z) {
            0 => match ($y) {
                0 => 'NOP',
                1 => "EX AF,AF'",
                2 => 'DJNZ ' . $this->relative(),
                3 => 'JR ' . $this->relative(),
                default => 'JR ' . self::CC[$y - 4] . ',' . $this->relative(),
            },
            1 => $q === 0 ? 'LD ' . self::RP[$p] . ',' . $this->word() : 'ADD HL,' . self::RP[$p],
            2 => $this->indirect($p, $q),
            3 => ($q === 0 ? 'INC ' : 'DEC ') . self::RP[$p],
            4 => 'INC ' . self::R[$y],
            5 => 'DEC ' . self::R[$y],
            6 => 'LD ' . self::R[$y] . ',' . $this->byte(),
            7 => self::ACC[$y],
            default => '',
        };
    }

    private function indirect(int $p, int $q): string
    {
        if ($q === 0) {
            return match ($p) {
                0 => 'LD (BC),A',
                1 => 'LD (DE),A',
                2 => 'LD (' . $this->word() . '),HL',
                3 => 'LD (' . $this->word() . '),A',
                default => '',
            };
        }

        return match ($p) {
            0 => 'LD A,(BC)',
            1 => 'LD A,(DE)',
            2 => 'LD HL,(' . $this->word() . ')',
            3 => 'LD A,(' . $this->word() . ')',
            default => '',
        };
    }

    private function x3(int $y, int $z, int $p, int $q): string
    {
        return match ($z) {
            0 => 'RET ' . self::CC[$y],
            1 => $q === 0 ? 'POP ' . self::RP2[$p]
                : match ($p) { 0 => 'RET', 1 => 'EXX', 2 => 'JP (HL)', 3 => 'LD SP,HL', default => '' },
            2 => 'JP ' . self::CC[$y] . ',' . $this->word(),
            3 => match ($y) {
                0 => 'JP ' . $this->word(),
                2 => 'OUT (' . $this->byte() . '),A',
                3 => 'IN A,(' . $this->byte() . ')',
                4 => 'EX (SP),HL',
                5 => 'EX DE,HL',
                6 => 'DI',
                7 => 'EI',
                default => '', // y=1 is the CB prefix, handled elsewhere
            },
            4 => 'CALL ' . self::CC[$y] . ',' . $this->word(),
            5 => $q === 0 ? 'PUSH ' . self::RP2[$p] : ($p === 0 ? 'CALL ' . $this->word() : ''),
            6 => self::ALU[$y] . $this->byte(),
            7 => sprintf('RST $%02X', $y * 8),
            default => '',
        };
    }

    private function cb(): string
    {
        $op = $this->fetch();
        $x = $op >> 6;
        $y = ($op >> 3) & 0x07;
        $z = $op & 0x07;

        return match ($x) {
            0 => self::ROT[$y] . self::R[$z],
            1 => 'BIT ' . $y . ',' . self::R[$z],
            2 => 'RES ' . $y . ',' . self::R[$z],
            3 => 'SET ' . $y . ',' . self::R[$z],
            default => '',
        };
    }

    private function ed(): string
    {
        $op = $this->fetch();
        $x = $op >> 6;
        $y = ($op >> 3) & 0x07;
        $z = $op & 0x07;
        $p = $y >> 1;
        $q = $y & 0x01;

        if ($x === 1) {
            return match ($z) {
                0 => $y === 6 ? 'IN (C)' : 'IN ' . self::R[$y] . ',(C)',
                1 => $y === 6 ? 'OUT (C),0' : 'OUT (C),' . self::R[$y],
                2 => ($q === 0 ? 'SBC HL,' : 'ADC HL,') . self::RP[$p],
                3 => $q === 0 ? 'LD (' . $this->word() . '),' . self::RP[$p] : 'LD ' . self::RP[$p] . ',(' . $this->word() . ')',
                4 => 'NEG',
                5 => $y === 1 ? 'RETI' : 'RETN',
                6 => 'IM ' . self::IM[$y],
                7 => ['LD I,A', 'LD R,A', 'LD A,I', 'LD A,R', 'RRD', 'RLD', 'NOP', 'NOP'][$y],
            };
        }

        if ($x === 2 && $z <= 3 && $y >= 4) {
            $names = [
                0 => ['LDI', 'LDD', 'LDIR', 'LDDR'],
                1 => ['CPI', 'CPD', 'CPIR', 'CPDR'],
                2 => ['INI', 'IND', 'INIR', 'INDR'],
                3 => ['OUTI', 'OUTD', 'OTIR', 'OTDR'],
            ];
            return $names[$z][$y - 4];
        }

        return sprintf('DB $ED,$%02X', $op);
    }

    private function indexed(string $ix): string
    {
        $op = $this->fetch();

        if ($op === 0xCB) {
            return $this->indexedCb($ix);
        }

        $d = static fn (int $b): string => $b < 0x80
            ? sprintf('+$%02X', $b)
            : sprintf('-$%02X', 256 - $b);
        $ixd = fn (): string => '(' . $ix . $d($this->fetch()) . ')';

        // The instructions that actually use the index register.
        return match ($op) {
            0x09, 0x19, 0x39 => 'ADD ' . $ix . ',' . self::RP[$op >> 4],
            0x29 => 'ADD ' . $ix . ',' . $ix,
            0x21 => 'LD ' . $ix . ',' . $this->word(),
            0x22 => 'LD (' . $this->word() . '),' . $ix,
            0x2A => 'LD ' . $ix . ',(' . $this->word() . ')',
            0x23 => 'INC ' . $ix,
            0x2B => 'DEC ' . $ix,
            0x34 => 'INC ' . $ixd(),
            0x35 => 'DEC ' . $ixd(),
            0x36 => 'LD ' . $ixd() . ',' . $this->byte(),
            0x46, 0x4E, 0x56, 0x5E, 0x66, 0x6E, 0x7E => 'LD ' . self::R[($op >> 3) & 7] . ',' . $ixd(),
            0x70, 0x71, 0x72, 0x73, 0x74, 0x75, 0x77 => 'LD ' . $ixd() . ',' . self::R[$op & 7],
            0x86, 0x8E, 0x96, 0x9E, 0xA6, 0xAE, 0xB6, 0xBE => self::ALU[($op >> 3) & 7] . $ixd(),
            0xE1 => 'POP ' . $ix,
            0xE5 => 'PUSH ' . $ix,
            0xE3 => 'EX (SP),' . $ix,
            0xE9 => 'JP (' . $ix . ')',
            0xF9 => 'LD SP,' . $ix,
            default => $ix . ': ' . $this->main($op), // DD acted as a no-op prefix
        };
    }

    private function indexedCb(string $ix): string
    {
        $d = $this->fetch();
        $offset = $d < 0x80 ? sprintf('+$%02X', $d) : sprintf('-$%02X', 256 - $d);
        $target = '(' . $ix . $offset . ')';

        $op = $this->fetch();
        $x = $op >> 6;
        $y = ($op >> 3) & 0x07;

        return match ($x) {
            0 => self::ROT[$y] . $target,
            1 => 'BIT ' . $y . ',' . $target,
            2 => 'RES ' . $y . ',' . $target,
            3 => 'SET ' . $y . ',' . $target,
            default => '',
        };
    }
}
