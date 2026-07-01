<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Io;

use PhpArch\Spectrum\Io\Typist;
use PhpArch\Spectrum\Machine\Spectrum48;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end: keystrokes pressed on the matrix are seen and decoded by the real
 * ROM. LAST-K (23560 / 0x5C08) is where the ROM stores the last key it read.
 *
 * Requires roms/48.rom; skipped if absent.
 */
#[Group('boot')]
final class KeyboardInputTest extends TestCase
{
    private const int LAST_K = 0x5C08;

    private function bootedMachine(): Spectrum48
    {
        $rom = __DIR__ . '/../../roms/48.rom';
        if (!is_file($rom)) {
            self::markTestSkipped('roms/48.rom not present');
        }

        $spectrum = new Spectrum48();
        $spectrum->loadRomFile($rom);
        $spectrum->reset();
        for ($i = 0; $i < 150; $i++) {   // reach the BASIC main loop
            $spectrum->runFrame();
        }

        return $spectrum;
    }

    public function testTypingADigitIsDecodedByTheRom(): void
    {
        $spectrum = $this->bootedMachine();
        $typist = new Typist($spectrum->keyboard, fn () => $spectrum->runFrame());

        $typist->type('1');

        self::assertSame(0x31, $spectrum->memory->peek(self::LAST_K), "ROM read '1'");
    }

    public function testALetterAtLineStartBecomesAKeyword(): void
    {
        $spectrum = $this->bootedMachine();
        $typist = new Typist($spectrum->keyboard, fn () => $spectrum->runFrame());

        $typist->type('P');

        // In keyword (K) mode the P key yields the PRINT token, 0xF5.
        self::assertSame(0xF5, $spectrum->memory->peek(self::LAST_K), 'P -> PRINT keyword');
    }
}
