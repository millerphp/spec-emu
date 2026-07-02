<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Tests\Snapshot;

use PhpArch\Spectrum\Machine\Spectrum48;
use PhpArch\Spectrum\Snapshot\SnaSnapshot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SnaSnapshot::class)]
final class SnaSnapshotTest extends TestCase
{
    public function testSaveThenLoadRestoresTheWholeState(): void
    {
        $a = new Spectrum48();
        $a->reset();
        $cpu = $a->cpu;

        // A distinctive state.
        $cpu->setBc(0x1234);
        $cpu->setDe(0x5678);
        $cpu->setHl(0x9ABC);
        $cpu->a = 0x42;
        $cpu->f = 0x81;
        $cpu->b_ = 0x11; $cpu->c_ = 0x22; $cpu->d_ = 0x33; $cpu->e_ = 0x44;
        $cpu->h_ = 0x55; $cpu->l_ = 0x66; $cpu->a_ = 0x77; $cpu->f_ = 0x88;
        $cpu->ix = 0xDEAD;
        $cpu->iy = 0xBEEF;
        $cpu->i = 0x3F;
        $cpu->interruptMode = 2;
        $cpu->iff1 = $cpu->iff2 = true;
        $cpu->pc = 0xABCD;
        $cpu->sp = 0xFF00;
        $a->ula->borderColour = 5;
        $a->memory->poke(0x8000, 0x99);
        $a->memory->poke(0xC000, 0xAA);

        $sna = SnaSnapshot::save($a);
        self::assertSame(27 + 0xC000, strlen($sna), '27-byte header + 48K RAM');

        $b = new Spectrum48();
        $b->reset();
        SnaSnapshot::load($b, $sna);
        $r = $b->cpu;

        self::assertSame(0xABCD, $r->pc, 'PC restored via the stack');
        self::assertSame(0xFF00, $r->sp, 'SP restored after popping PC');
        self::assertSame(0x1234, $r->bc());
        self::assertSame(0x5678, $r->de());
        self::assertSame(0x9ABC, $r->hl());
        self::assertSame(0x42, $r->a);
        self::assertSame(0x81, $r->f);
        self::assertSame(0xDEAD, $r->ix);
        self::assertSame(0xBEEF, $r->iy);
        self::assertSame(0x3F, $r->i);
        self::assertSame(2, $r->interruptMode);
        self::assertTrue($r->iff1);
        self::assertSame(0x55, $r->h_);
        self::assertSame(0x88, $r->f_);
        self::assertSame(5, $b->ula->borderColour);
        self::assertSame(0x99, $b->memory->peek(0x8000));
        self::assertSame(0xAA, $b->memory->peek(0xC000));
    }

    public function testRejectsWrongSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SnaSnapshot::load(new Spectrum48(), 'too short');
    }
}
