<?php

namespace App\Support\Payment;

/** All supported Keepz currencies use two minor digits; no one-cent tolerance. */
final class KeepzMoney
{
    public static function minorUnits(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) return null;
        if (is_float($value)) {
            if (!is_finite($value) || abs($value * 100 - round($value * 100)) > 0.000001) return null;
            $value = number_format($value, 2, '.', '');
        }
        if (!preg_match('/^(\d{1,12})(?:\.(\d{1,2}))?$/D', (string) $value, $matches)) return null;
        return (int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    public static function same(mixed $left, mixed $right): bool
    {
        $minor = self::minorUnits($left);
        return $minor !== null && $minor === self::minorUnits($right);
    }
}
