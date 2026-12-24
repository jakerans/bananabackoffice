<?php

namespace App\Support;

use Brick\Math\BigInteger;

class Money
{
    /** The largest amount accepted, in cents: ten million dollars. Anything above it is a typing mistake. */
    public const int MAX_CENTS = 1_000_000_000;

    /**
     * Read an amount of money as a person types it, in dollars, and give it
     * back in cents: "8450", "8,450", "$8,450.50". Cents are optional and at
     * most two digits.
     *
     * Validate grouping before removing commas so a decimal comma can
     * never turn cents into dollars. Only specific workflows allow zero.
     */
    public static function toCents(?string $typed, bool $allowZero = false): ?int
    {
        $amount = trim((string) $typed);

        if (preg_match('/^\$?(\d{1,9}|[1-9]\d{0,2}(?:,\d{3}){1,2})(?:\.(\d{1,2}))?$/D', $amount, $parts) !== 1) {
            return null;
        }

        $dollars = (int) str_replace(',', '', $parts[1]);
        $cents = $dollars * 100 + (int) str_pad($parts[2] ?? '', 2, '0');

        return ($allowZero || $cents > 0) && $cents <= self::MAX_CENTS ? $cents : null;
    }

    /**
     * Distribute cents by positive weights. Largest remainders get spare cents in target ID order.
     *
     * @param  array<int,int>  $weights
     * @return array<int,int>
     */
    public static function allocate(int $pool, array $weights): array
    {
        ksort($weights);
        $total = array_sum($weights);
        if (! $pool || ! $total) {
            return [];
        }
        $shares = $fractions = [];
        foreach ($weights as $id => $weight) {
            [$share, $remainder] = BigInteger::of($pool)->multipliedBy($weight)->quotientAndRemainder($total);
            $shares[$id] = $share->toInt();
            $fractions[$id] = $remainder->toInt();
        }
        arsort($fractions);
        foreach (array_slice(array_keys($fractions), 0, $pool - array_sum($shares)) as $id) {
            $shares[$id]++;
        }

        return $shares;
    }

    /**
     * Show an amount kept in cents, in dollars: "$8,450", or "$8,450.50" when
     * it has cents. An amount below zero, as a month's figures can be after a
     * correction, reads "-$8,450".
     */
    public static function format(int $cents, bool $showCents = false): string
    {
        return ($cents < 0 ? '-' : '').'$'.number_format(abs($cents) / 100, ! $showCents && $cents % 100 === 0 ? 0 : 2);
    }
}
