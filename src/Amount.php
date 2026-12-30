<?php

declare(strict_types=1);

namespace Turmite\ShopwarePayment;

/**
 * Writes order totals like the Turmite SDK writes amounts: `49.90` is `49.9`.
 */
final class Amount
{
    private const DECIMALS = 4;

    public static function text(float $total): string
    {
        return rtrim(rtrim(number_format($total, self::DECIMALS, '.', ''), '0'), '.');
    }
}
