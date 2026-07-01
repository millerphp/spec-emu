<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Cpu;

use PhpArch\Spectrum\Tests\Support\CpmHarness;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Runs Frank Cringle's prelim.com — the preliminary Z80 conformance test. It
 * exercises loads, arithmetic, flags, the stack, CALL/RET, register exchanges
 * and IX/IY, and is fast enough to live in the normal test suite.
 *
 * The full zexdoc/zexall exercisers run for minutes; use `bin/z80test zexdoc`
 * for those rather than the unit-test suite.
 */
#[Group('conformance')]
final class PrelimTest extends TestCase
{
    public function testPrelimProgramCompletes(): void
    {
        $file = __DIR__ . '/../fixtures/z80/prelim.com';
        self::assertFileExists($file, 'prelim.com fixture is missing');

        $harness = new CpmHarness();
        $harness->load($file);
        $completed = $harness->run(2_000_000);

        self::assertTrue($completed, 'prelim.com did not finish within the budget');
        self::assertStringContainsString('Preliminary tests complete', $harness->output);
    }
}
