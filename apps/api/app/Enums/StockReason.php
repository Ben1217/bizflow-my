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
    // Only a credit note uses it, for goods that came back.
    case GoodsReturned = 'goods_returned';
    // Only cancelling a credit note uses it, to take those goods back out.
    case ReturnCancelled = 'return_cancelled';

    // Only the app writes these, together with a document.
    public const OF_DOCUMENTS = [self::Sale, self::SaleCancelled, self::GoodsReturned, self::ReturnCancelled];

    // These undo or repeat a sale from when the product was tracked, so they also work when it no longer is.
    public const AFTER_A_SALE = [self::SaleCancelled, self::GoodsReturned, self::ReturnCancelled];

    /**
     * What to add to the stock, or take away when negative.
     *
     * @param  Number  $entered  how many the user typed: the counted stock for a stocktake, never negative
     */
    public function change(Number $entered, Number $level): Number
    {
        return match ($this) {
            self::OpeningBalance, self::Receipt, self::SaleCancelled, self::GoodsReturned => $entered,
            self::Damage, self::Sale, self::ReturnCancelled => $entered->mul(-1),
            self::Stocktake => $entered->sub($level),
        };
    }
}
