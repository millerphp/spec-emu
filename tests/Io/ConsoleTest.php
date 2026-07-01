<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Io;

use PhpArch\Spectrum\Io\Console;
use PhpArch\Spectrum\Io\RawTerminal;
use PhpArch\Spectrum\Machine\Spectrum48;
use PhpArch\Spectrum\Video\TextRenderer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Console::class)]
final class ConsoleTest extends TestCase
{
    public function testHeadlessRunPaintsToTheAlternateScreen(): void
    {
        $spectrum = new Spectrum48();
        $spectrum->reset();

        $output = fopen('php://memory', 'w+');
        self::assertIsResource($output);

        $console = new Console($spectrum, new TextRenderer(), new RawTerminal(), $output);
        $console->run(maxFrames: 3);

        rewind($output);
        $written = (string) stream_get_contents($output);
        fclose($output);

        self::assertStringContainsString("\e[?1049h", $written, 'entered the alternate screen');
        self::assertStringContainsString("\e[?1049l", $written, 'and restored it on exit');
        self::assertStringContainsString('Ctrl-C to quit', $written);
    }

    public function testMaxFramesStopsTheLoop(): void
    {
        $spectrum = new Spectrum48();
        $spectrum->reset();
        $before = $spectrum->frames;

        $output = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        (new Console($spectrum, new TextRenderer(), new RawTerminal(), $output))
            ->run(maxFrames: 5);
        fclose($output);

        self::assertSame($before + 5, $spectrum->frames, 'ran exactly five frames');
    }
}
