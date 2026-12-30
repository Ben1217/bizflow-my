<?php

namespace App\Stock;

use RuntimeException;

/**
 * The message is written for the user, and the field says which input it belongs to.
 */
class StockChangeRefusedException extends RuntimeException
{
    private function __construct(public readonly string $field, string $message, public readonly ?string $level = null)
    {
        parent::__construct($message);
    }

    public static function notTracked(): self
    {
        return new self('quantity', 'This product does not track stock.');
    }

    public static function hasHistory(): self
    {
        return new self('reason', 'This product already has stock history. Use a stocktake to correct it.');
    }

    public static function notEnough(string $level): self
    {
        // 3.5000 is easier to read as 3.5, and the column always has decimals.
        $shortLevel = rtrim(rtrim($level, '0'), '.');

        return new self('quantity', "There is not enough stock. The current level is {$shortLevel}.", $shortLevel);
    }
}
