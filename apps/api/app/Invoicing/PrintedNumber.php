<?php

namespace App\Invoicing;

/**
 * Writes numbers the way the pages show them, see formatMoney.ts and formatQuantity.ts in apps/web. They stay text,
 * because number_format() turns them into floats, which lose digits of large amounts.
 */
final class PrintedNumber
{
    public static function money(string $amount): string
    {
        [$whole, $decimals] = [...explode('.', $amount, 2), ''];

        return preg_replace('/\B(?=(\d{3})+$)/', ',', $whole).($decimals === '' ? '' : ".{$decimals}");
    }

    /**
     * Always with at least two decimals: 19.9000 becomes 19.90.
     */
    public static function price(string $price): string
    {
        return self::money((string) preg_replace('/(\.\d{2}\d*?)0+$/', '$1', $price));
    }

    /**
     * Without needless zeros: 3.0000 becomes 3.
     */
    public static function quantity(string $quantity): string
    {
        return self::money((string) preg_replace('/\.?0+$/', '', $quantity));
    }
}
