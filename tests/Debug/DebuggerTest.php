<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Debug;

use PhpArch\Spectrum\Cpu\Z80;
use PhpArch\Spectrum\Debug\Debugger;
use PhpArch\Spectrum\Memory\Memory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Debugger::class)]
final class DebuggerTest extends TestCase
{
    /** @param list<int> $program */
    private function debugger(array $program): Debugger
    {
        $memory = new Memory();
        foreach ($program as $i => $byte) {
            $memory->poke(0x8000 + $i, $byte);
        }
        $cpu = new Z80($memory);
        $cpu->reset();
        $cpu->pc = 0x8000;

        return new Debugger($cpu, $memory);
    }

    public function testStateLineShowsDisassemblyAndRegisters(): void
    {
        $line = $this->debugger([0x3E, 0x7F])->stateLine(); // LD A,$7F

        self::assertStringContainsString('8000', $line);
        self::assertStringContainsString('LD A,$7F', $line);
        self::assertStringContainsString('AF=', $line);
        self::assertStringContainsString('SP=', $line);
    }

    public function testTraceOfTheSumProgram(): void
    {
        // LD A,0 ; LD B,10 ; loop: ADD A,B ; DJNZ loop ; HALT
        $trace = $this->debugger([
            0x3E, 0x00, 0x06, 0x0A, 0x80, 0x10, 0xFD, 0x76,
        ])->trace(100);

        self::assertStringContainsString('LD A,$00', $trace);
        self::assertStringContainsString('LD B,$0A', $trace);
        self::assertStringContainsString('ADD A,B', $trace);
        self::assertStringContainsString('DJNZ', $trace);
        self::assertStringContainsString('HALT', $trace);
    }
}
