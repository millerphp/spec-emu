<?php

declare(strict_types=1);

namespace PhpArch\Spectrum\Io;

/**
 * The Spectrum keyboard: 40 keys wired as an 8x5 matrix, read through port
 * 0xFE. The high byte of the port address (A8-A15) selects which half-row(s)
 * to sense; the read returns 5 active-low key bits on D0-D4 (0 = pressed).
 *
 * The matrix, by half-row (the address line pulled low) and bit D0..D4:
 *
 *   A8  (0xFE): CAPS SHIFT  Z  X  C  V
 *   A9  (0xFD): A  S  D  F  G
 *   A10 (0xFB): Q  W  E  R  T
 *   A11 (0xF7): 1  2  3  4  5
 *   A12 (0xEF): 0  9  8  7  6
 *   A13 (0xDF): P  O  I  U  Y
 *   A14 (0xBF): ENTER  L  K  J  H
 *   A15 (0x7F): SPACE  SYM SHIFT  M  N  B
 */
final class Keyboard
{
    public const string CAPS_SHIFT = 'CAPS SHIFT';
    public const string SYM_SHIFT  = 'SYM SHIFT';
    public const string ENTER      = 'ENTER';
    public const string SPACE      = 'SPACE';

    /** @var list<list<string>> [row][bit] -> key label */
    private const array MATRIX = [
        [self::CAPS_SHIFT, 'Z', 'X', 'C', 'V'],
        ['A', 'S', 'D', 'F', 'G'],
        ['Q', 'W', 'E', 'R', 'T'],
        ['1', '2', '3', '4', '5'],
        ['0', '9', '8', '7', '6'],
        ['P', 'O', 'I', 'U', 'Y'],
        [self::ENTER, 'L', 'K', 'J', 'H'],
        [self::SPACE, self::SYM_SHIFT, 'M', 'N', 'B'],
    ];

    /**
     * The eight half-rows, each a 5-bit active-low value (1 = released).
     *
     * @var list<int>
     */
    private array $halfRows = [0x1F, 0x1F, 0x1F, 0x1F, 0x1F, 0x1F, 0x1F, 0x1F];

    /** @var array<string, array{int,int}> Label -> [row, bit], built once from MATRIX. */
    private array $positions;

    public function __construct()
    {
        $this->positions = [];
        foreach (self::MATRIX as $row => $labels) {
            foreach ($labels as $bit => $label) {
                $this->positions[$label] = [$row, $bit];
            }
        }
    }

    /** Press a key by its label (clears its active-low matrix bit). */
    public function press(string $label): void
    {
        [$row, $bit] = $this->position($label);
        $this->halfRows[$row] &= ~(1 << $bit) & 0x1F;
    }

    /** Release a key by its label. */
    public function release(string $label): void
    {
        [$row, $bit] = $this->position($label);
        $this->halfRows[$row] |= (1 << $bit);
    }

    /** Release every key. */
    public function releaseAll(): void
    {
        $this->halfRows = [0x1F, 0x1F, 0x1F, 0x1F, 0x1F, 0x1F, 0x1F, 0x1F];
    }

    /**
     * Sense the keyboard for a port 0xFE read: an active-low bit is cleared for
     * every selected half-row (those whose address line is low) that has a
     * pressed key.
     */
    public function sense(int $highAddressByte): int
    {
        $result = 0x1F;
        for ($row = 0; $row < 8; $row++) {
            if (($highAddressByte & (1 << $row)) === 0) {
                $result &= $this->halfRows[$row];
            }
        }

        return $result;
    }

    /**
     * The matrix position of a key label.
     *
     * @return array{int,int} [row, bit]
     */
    public function position(string $label): array
    {
        return $this->positions[$label]
            ?? throw new \InvalidArgumentException("Unknown key: {$label}");
    }
}
