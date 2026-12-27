<?php

namespace App\Enums;

use BcMath\Number;

enum StockReason: string
{
    case OpeningBalance = 'opening_balance';
    case Stocktake = 'stocktake';
    case Damage = 'damage';
    case Receipt = 'receipt';
    // Only issuing an invoice uses it, see AdjustStockRequest.
    case Sale = 'sale';
    // Only cancelling an invoice uses it, to give back its sale.
    case SaleCancelled = 'sale_cancelled';

    /**
     * What to add to the stock, or take away when negative.
     *
     * @param  Number  $entered  how many the user typed: the counted stock for a stocktake, never negative
     */
    public function change(Number $entered, Number $level): Number
    {
        return match ($this) {
            self::OpeningBalance, self::Receipt, self::SaleCancelled => $entered,
            self::Damage, self::Sale => $entered->mul(-1),
            self::Stocktake => $entered->sub($level),
        };
    }
}
