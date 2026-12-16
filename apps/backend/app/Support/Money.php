<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Exact money math in minor units (paisa). Never uses floats.
 */
final class Money
{
    public static function applyBps(int $amount, int $bps): int
    {
        if ($bps === 0 || $amount === 0) {
            return 0;
        }

        return self::sign($amount) * self::divRound(abs($amount) * $bps, 10_000);
    }

    public static function divRound(int $numerator, int $denominator): int
    {
        if ($denominator === 0) {
            throw new DomainException('Cannot divide money by zero.');
        }

        $negative = $numerator < 0;
        $value = intdiv(abs($numerator) + intdiv(abs($denominator), 2), abs($denominator));

        return $negative ? -$value : $value;
    }

    /**
     * @return array{net: int, tax: int}
     */
    public static function splitInclusive(int $gross, int $bps): array
    {
        if ($bps <= 0) {
            return ['net' => $gross, 'tax' => 0];
        }

        $net = self::divRound($gross * 10_000, 10_000 + $bps);
        return ['net' => $net, 'tax' => $gross - $net];
    }

    public static function format(int $minor, string $currency = 'PKR'): string
    {
        $sign = $minor < 0 ? '-' : '';
        $minor = abs($minor);
        $major = intdiv($minor, 100);
        $fraction = str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);

        return $sign.$currency.' '.number_format($major, 0, '.', ',').'.'.$fraction;
    }

    public static function rupeesToMinor(int $rupees): int
    {
        return $rupees * 100;
    }

    private static function sign(int $amount): int
    {
        return $amount < 0 ? -1 : 1;
    }
}
