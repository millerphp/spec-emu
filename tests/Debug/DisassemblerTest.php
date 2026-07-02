<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Debug;

use PhpArch\Spectrum\Debug\Disassembler;
use PhpArch\Spectrum\Memory\Memory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Disassembler::class)]
final class DisassemblerTest extends TestCase
{
    /**
     * @param list<int> $bytes
     */
    #[DataProvider('instructions')]
    public function testDisassembles(array $bytes, string $expected, int $length): void
    {
        $memory = new Memory();
        foreach ($bytes as $i => $byte) {
            $memory->poke(0x8000 + $i, $byte);
        }

        [$text, $len] = (new Disassembler())->disassemble($memory, 0x8000);

        self::assertSame($expected, $text);
        self::assertSame($length, $len);
    }

    /** @return iterable<string, array{list<int>, string, int}> */
    public static function instructions(): iterable
    {
        yield 'NOP'          => [[0x00], 'NOP', 1];
        yield 'LD A,n'       => [[0x3E, 0x7F], 'LD A,$7F', 2];
        yield 'LD B,C'       => [[0x41], 'LD B,C', 1];
        yield 'ADD A,B'      => [[0x80], 'ADD A,B', 1];
        yield 'LD HL,nn'     => [[0x21, 0x34, 0x12], 'LD HL,$1234', 3];
        yield 'LD (nn),A'    => [[0x32, 0x00, 0x40], 'LD ($4000),A', 3];
        yield 'JP nn'        => [[0xC3, 0x00, 0x80], 'JP $8000', 3];
        yield 'JR e'         => [[0x18, 0x05], 'JR $8007', 2]; // 0x8002 + 5
        yield 'DJNZ e back'  => [[0x10, 0xFB], 'DJNZ $7FFD', 2]; // 0x8002 - 3
        yield 'HALT'         => [[0x76], 'HALT', 1];
        yield 'RET'          => [[0xC9], 'RET', 1];
        yield 'CALL nn'      => [[0xCD, 0x06, 0x80], 'CALL $8006', 3];
        yield 'RST 38'       => [[0xFF], 'RST $38', 1];
        yield 'OUT (n),A'    => [[0xD3, 0xFE], 'OUT ($FE),A', 2];
        yield 'CB RLC B'     => [[0xCB, 0x00], 'RLC B', 2];
        yield 'CB BIT 7,A'   => [[0xCB, 0x7F], 'BIT 7,A', 2];
        yield 'CB SET 0,(HL)' => [[0xCB, 0xC6], 'SET 0,(HL)', 2];
        yield 'ED LDIR'      => [[0xED, 0xB0], 'LDIR', 2];
        yield 'ED SBC HL,BC' => [[0xED, 0x42], 'SBC HL,BC', 2];
        yield 'ED NEG'       => [[0xED, 0x44], 'NEG', 2];
        yield 'ED unknown'   => [[0xED, 0x00], 'DB $ED,$00', 2];
        yield 'DD LD (IX+d),n' => [[0xDD, 0x36, 0x02, 0xAB], 'LD (IX+$02),$AB', 4];
        yield 'DD ADD IX,BC' => [[0xDD, 0x09], 'ADD IX,BC', 2];
        yield 'DD LD r,(IX+d)' => [[0xDD, 0x7E, 0x05], 'LD A,(IX+$05)', 3];
        yield 'FD SET via CB' => [[0xFD, 0xCB, 0x00, 0xC6], 'SET 0,(IY+$00)', 4];
    }
}
