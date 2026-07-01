<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Video;

use PhpArch\Spectrum\Machine\Spectrum48;
use PhpArch\Spectrum\Memory\Memory;
use PhpArch\Spectrum\Video\TextRenderer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[CoversClass(TextRenderer::class)]
final class TextRendererTest extends TestCase
{
    public function testProducesA24x32Grid(): void
    {
        $render = (new TextRenderer())->render(new Memory(), colour: false);
        $lines = explode("\n", rtrim($render, "\n"));

        self::assertCount(24, $lines, '24 character rows');
        foreach ($lines as $line) {
            self::assertSame(32, mb_strlen($line), '32 characters per row');
        }
    }

    #[Group('boot')]
    public function testReadsTheCopyrightLineFromTheBootedRom(): void
    {
        $rom = __DIR__ . '/../../roms/48.rom';
        if (!is_file($rom)) {
            self::markTestSkipped('roms/48.rom not present');
        }

        $spectrum = new Spectrum48();
        $spectrum->loadRomFile($rom);
        $spectrum->reset();
        for ($i = 0; $i < 150; $i++) {
            $spectrum->runFrame();
        }

        $text = (new TextRenderer())->render($spectrum->memory, colour: false);

        self::assertStringContainsString('1982 Sinclair Research', $text);
    }
}
