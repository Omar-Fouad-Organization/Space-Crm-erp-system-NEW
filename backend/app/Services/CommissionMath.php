<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/** Monetary calculations never pass through binary floating point. */
final class CommissionMath
{
    public static function cents(string|int $value): int
    {
        return BigDecimal::of((string) $value)->multipliedBy(100)->toScale(0, RoundingMode::UNNECESSARY)->toInt();
    }

    public static function money(int $value): string
    {
        return (string) BigDecimal::of($value)->dividedBy(100, 2);
    }

    public static function proportion(int $pool, int $part, int $whole): int
    {
        if ($pool < 0 || $part < 0 || $whole <= 0) {
            throw new \InvalidArgumentException('A nonnegative monetary ratio and positive denominator are required.');
        }

        return BigDecimal::of($pool)->multipliedBy($part)->dividedBy($whole, 0, RoundingMode::HALF_UP)->toInt();
    }

    /** Mirrors existing negotiated-price rounding; VAT is excluded from the ceiling. */
    public static function terms(object $deal): array
    {
        $gross = self::cents((string) $deal->amount);
        $rate = self::cents((string) ($deal->commission_percentage ?? '0'));
        if ($gross <= 0 || $rate < 0 || $rate > 10000) {
            throw new \InvalidArgumentException('Invalid commission pricing.');
        }
        if (($deal->base_price ?? null) !== null) {
            $base = self::cents((string) $deal->base_price);
            $discount = self::proportion($base, self::cents((string) ($deal->discount_percentage ?? '0')), 10000);
            $net = $base - $discount;
            $tax = self::proportion($net, self::cents((string) ($deal->tax_percentage ?? '0')), 10000);
            if ($net + $tax !== $gross) {
                throw new \InvalidArgumentException('Negotiated gross, discount and VAT must reconcile.');
            }
        } else {
            $taxRate = self::cents((string) ($deal->tax_percentage ?? '0'));
            $net = self::proportion($gross, 10000, 10000 + $taxRate);
            $tax = $gross - $net;
        }

        return ['gross' => $gross, 'net' => $net, 'vat' => $tax,
            'rate' => self::money($rate), 'ceiling' => self::proportion($net, $rate, 10000)];
    }
}
