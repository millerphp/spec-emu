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
    private function console(Spectrum48 $spectrum, mixed $output): Console
    {
        $renderer = new TextRenderer();

        return new Console(
            $spectrum,
            fn (): string => $renderer->render($spectrum->memory, $spectrum->romFrameCounter()),
            new RawTerminal(),
            null,      // no audio in the headless test
            $output,
        );
    }

    public function testHeadlessRunPaintsToTheAlternateScreen(): void
    {
        $spectrum = new Spectrum48();
        $spectrum->reset();

        $output = fopen('php://memory', 'w+');
        self::assertIsResource($output);

        $this->console($spectrum, $output)->run(maxFrames: 3);

        rewind($output);
        $written = (string) stream_get_contents($output);
        fclose($output);

        self::assertStringContainsString("\e[?1049h", $written, 'entered the alternate screen');
        self::assertStringContainsString("\e[?1049l", $written, 'and restored it on exit');
        self::assertStringContainsString('Ctrl-C', $written);
    }

    public function testMaxFramesStopsTheLoop(): void
    {
        $spectrum = new Spectrum48();
        $spectrum->reset();
        $before = $spectrum->frames;

        $output = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        $this->console($spectrum, $output)->run(maxFrames: 5);
        fclose($output);

        self::assertSame($before + 5, $spectrum->frames, 'ran exactly five frames');
    }
}
