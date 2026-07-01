<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Machine;

use PhpArch\Spectrum\Machine\Spectrum48;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end proof that the real ROM boots through the frame loop: it sizes
 * RAM, enables interrupts, and its 50 Hz FRAMES counter starts ticking. We
 * can't see the screen until Article 5, but the machine is genuinely alive.
 *
 * Requires roms/48.rom; skipped if absent.
 */
#[Group('boot')]
final class BootTest extends TestCase
{
    public function testRomBootsAndServicesInterrupts(): void
    {
        $rom = __DIR__ . '/../../roms/48.rom';
        if (!is_file($rom)) {
            self::markTestSkipped('roms/48.rom not present');
        }

        $spectrum = new Spectrum48();
        $spectrum->loadRomFile($rom);
        $spectrum->reset();

        // ~2.4 s of emulated time — long enough to finish the RAM test and
        // reach the interrupt-driven main loop.
        for ($i = 0; $i < 120; $i++) {
            $spectrum->runFrame();
        }

        self::assertSame(120, $spectrum->frames);
        self::assertTrue($spectrum->cpu->iff1, 'ROM enabled interrupts');
        self::assertSame(1, $spectrum->cpu->interruptMode, 'ROM selects IM 1');
        self::assertLessThan(0x4000, $spectrum->cpu->pc, 'executing in ROM (main loop)');
        self::assertGreaterThan(0, $spectrum->romFrameCounter(), 'FRAMES counter ticking');

        // Post-RAM-test system variables a 48K machine must set.
        $pRamt = $spectrum->memory->peek(0x5CB4) | ($spectrum->memory->peek(0x5CB5) << 8);
        self::assertSame(0xFFFF, $pRamt, 'physical RAM top = 0xFFFF on a 48K');
    }
}
