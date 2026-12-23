<?php

namespace App\Services\Arkan;

use InvalidArgumentException;

/**
 * Exact fixed-scale (3 decimals, KWD) arithmetic for Arkan financial
 * reconciliation (#4454 W04). Unavailable source values are represented as
 * null and are never coerced to zero.
 */
final class ArkanDecimal
{
    public const SCALE = 3;

    public const UNAVAILABLE = 'unavailable';

    public const MATCHED = 'match';

    public const MISMATCH = 'mismatch';

    private const FACTOR = 1000;

    public static function normalize(mixed $value): ?string
    {
        $minor = self::toMinor($value);

        return $minor === null ? null : self::fromMinor($minor);
    }

    public static function add(mixed $left, mixed $right): ?string
    {
        $a = self::toMinor($left);
        $b = self::toMinor($right);

        return $a === null || $b === null ? null : self::fromMinor($a + $b);
    }

    public static function sub(mixed $left, mixed $right): ?string
    {
        $a = self::toMinor($left);
        $b = self::toMinor($right);

        return $a === null || $b === null ? null : self::fromMinor($a - $b);
    }

    /** @param  iterable<mixed>  $values */
    public static function sum(iterable $values): ?string
    {
        $total = 0;
        foreach ($values as $value) {
            $minor = self::toMinor($value);
            if ($minor === null) {
                return null;
            }
            $total += $minor;
        }

        return self::fromMinor($total);
    }

    public static function compare(mixed $source, mixed $native): string
    {
        $a = self::toMinor($source);
        $b = self::toMinor($native);

        if ($a === null || $b === null) {
            return self::UNAVAILABLE;
        }

        return $a === $b ? self::MATCHED : self::MISMATCH;
    }

    public static function toMinor(mixed $value): ?int
    {
        if ($value === null || is_bool($value) || is_array($value) || is_object($value)) {
            return null;
        }

        if (is_int($value)) {
            return $value * self::FACTOR;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                return null;
            }
            $value = number_format($value, 6, '.', '');
        }

        $text = str_replace([',', ' '], '', trim((string) $value));
        if (preg_match('/^([+-])?(\d{1,15})(?:\.(\d*))?$/D', $text, $m) !== 1) {
            return null;
        }

        $negative = $m[1] === '-';
        $fraction = str_pad($m[3] ?? '', self::SCALE + 1, '0');
        $minor = ((int) $m[2]) * self::FACTOR + (int) substr($fraction, 0, self::SCALE);
        if ((int) $fraction[self::SCALE] >= 5) {
            $minor++;
        }

        return $negative ? -$minor : $minor;
    }

    public static function fromMinor(int $minor): string
    {
        if ($minor === PHP_INT_MIN) {
            throw new InvalidArgumentException('Amount out of range.');
        }

        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);

        return sprintf('%s%d.%03d', $sign, intdiv($abs, self::FACTOR), $abs % self::FACTOR);
    }
}
