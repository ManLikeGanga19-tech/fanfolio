<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use InvalidArgumentException;

/**
 * A 64-bit perceptual hash (DCT pHash) of a 32×32 greyscale frame, as 16 hex characters.
 * Near-identical pictures (re-encoded, resized, lightly edited) get hashes a few bits
 * apart, which is how a re-upload of someone else's file is spotted (spec index(phash),
 * D-28).
 *
 * Integers only (the build forbids floats): the cosines are fixed-point, scaled by 2^14.
 */
final class PerceptualHash
{
    public const int SIDE = 32;

    /** round(cos((2x + 1)uπ / 64) × 16384) for the 8 lowest frequencies u. */
    private const array COS = [
        [16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384, 16384],
        [16364, 16207, 15893, 15426, 14811, 14053, 13160, 12140, 11003, 9760, 8423, 7005, 5520, 3981, 2404, 804, -804, -2404, -3981, -5520, -7005, -8423, -9760, -11003, -12140, -13160, -14053, -14811, -15426, -15893, -16207, -16364],
        [16305, 15679, 14449, 12665, 10394, 7723, 4756, 1606, -1606, -4756, -7723, -10394, -12665, -14449, -15679, -16305, -16305, -15679, -14449, -12665, -10394, -7723, -4756, -1606, 1606, 4756, 7723, 10394, 12665, 14449, 15679, 16305],
        [16207, 14811, 12140, 8423, 3981, -804, -5520, -9760, -13160, -15426, -16364, -15893, -14053, -11003, -7005, -2404, 2404, 7005, 11003, 14053, 15893, 16364, 15426, 13160, 9760, 5520, 804, -3981, -8423, -12140, -14811, -16207],
        [16069, 13623, 9102, 3196, -3196, -9102, -13623, -16069, -16069, -13623, -9102, -3196, 3196, 9102, 13623, 16069, 16069, 13623, 9102, 3196, -3196, -9102, -13623, -16069, -16069, -13623, -9102, -3196, 3196, 9102, 13623, 16069],
        [15893, 12140, 5520, -2404, -9760, -14811, -16364, -14053, -8423, -804, 7005, 13160, 16207, 15426, 11003, 3981, -3981, -11003, -15426, -16207, -13160, -7005, 804, 8423, 14053, 16364, 14811, 9760, 2404, -5520, -12140, -15893],
        [15679, 10394, 1606, -7723, -14449, -16305, -12665, -4756, 4756, 12665, 16305, 14449, 7723, -1606, -10394, -15679, -15679, -10394, -1606, 7723, 14449, 16305, 12665, 4756, -4756, -12665, -16305, -14449, -7723, 1606, 10394, 15679],
        [15426, 8423, -2404, -12140, -16364, -13160, -3981, 7005, 14811, 15893, 9760, -804, -11003, -16207, -14053, -5520, 5520, 14053, 16207, 11003, 804, -9760, -15893, -14811, -7005, 3981, 13160, 16364, 12140, 2404, -8423, -15426],
    ];

    /**
     * @param  string  $gray  32×32 = 1,024 bytes, one byte per pixel, row by row
     */
    public static function of(string $gray): string
    {
        if (strlen($gray) !== self::SIDE * self::SIDE) {
            throw new InvalidArgumentException('A perceptual hash needs a 32×32 greyscale frame.');
        }

        /** @var list<int> $pixels */
        $pixels = array_values(unpack('C*', $gray) ?: []);

        // Rows first: R[u][y] = Σx p[y][x]·C[u][x]; then columns: D[u][v] = Σy R[u][y]·C[v][y].
        $rows = [];
        for ($u = 0; $u < 8; $u++) {
            for ($y = 0; $y < self::SIDE; $y++) {
                $sum = 0;
                for ($x = 0; $x < self::SIDE; $x++) {
                    $sum += $pixels[$y * self::SIDE + $x] * self::COS[$u][$x];
                }
                $rows[$u][$y] = $sum;
            }
        }

        $coefficients = [];
        for ($u = 0; $u < 8; $u++) {
            for ($v = 0; $v < 8; $v++) {
                $sum = 0;
                for ($y = 0; $y < self::SIDE; $y++) {
                    $sum += $rows[$u][$y] * self::COS[$v][$y];
                }
                $coefficients[] = $sum;
            }
        }

        // The DC term is the overall brightness; the median of the other 63 sets the bits.
        $ac = array_slice($coefficients, 1);
        sort($ac);
        $median = $ac[31];

        $hex = '';
        foreach (array_chunk($coefficients, 4) as $nibble) {
            $value = 0;
            foreach ($nibble as $coefficient) {
                $value = ($value << 1) | ($coefficient > $median ? 1 : 0);
            }
            $hex .= dechex($value);
        }

        return $hex;
    }

    /** How many of the 64 bits differ: 0 is identical, under about 10 is the same picture. */
    public static function distance(string $a, string $b): int
    {
        $bits = 0;

        foreach (str_split(str_pad($a, 16, '0', STR_PAD_LEFT)) as $i => $char) {
            $bits += substr_count(decbin(hexdec($char) ^ hexdec(str_pad($b, 16, '0', STR_PAD_LEFT)[$i])), '1');
        }

        return $bits;
    }
}
