<?php

namespace App\Actions;

use App\Enums\StockReason;
use App\Models\Product;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\User;
use App\Stock\StockChangeRefusedException;
use App\Tenancy\CurrentCompany;
use BcMath\Number;
use Illuminate\Support\Facades\DB;

/**
 * The only place that may change stock. It adds a movement and updates the level together, or does neither.
 */
class ChangeStock
{
    // MySQL cancels one of two transactions that wait for each other, and that one can simply run again.
    private const ATTEMPTS = 3;

    public function __construct(private readonly CurrentCompany $currentCompany) {}

    /**
     * @param  numeric-string  $quantity  see StockReason::change()
     * @param  bool  $mayGoBelowZero  only when the change already happened elsewhere, so that refusing it helps nobody
     *
     * @throws StockChangeRefusedException
     */
    public function handle(
        Product $product,
        StockReason $reason,
        string $quantity,
        ?string $note,
        ?User $user,
        bool $mayGoBelowZero = false,
    ): StockMovement {
        return DB::transaction(function () use ($product, $reason, $quantity, $note, $user, $mayGoBelowZero): StockMovement {
            // The product always exists, so locking it makes changes of its stock wait for each other, also the first.
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            $isFirstChange = $this->addMissingLevel($product);
            // Locked too, because inside a longer transaction a normal read could return an older level.
            $level = StockLevel::query()->where('product_id', $product->id)->lockForUpdate()->firstOrFail();

            $before = new Number($level->quantity);
            $change = $reason->change(new Number($quantity), $before);
            $after = $before->add($change);
            $this->refuseImpossibleChange($product, $reason, $isFirstChange, $change, $before, $after, $mayGoBelowZero);

            $level->forceFill(['quantity' => (string) $after])->save();

            return $this->addMovement($product, $reason, $change, $after, $note, $user);
        }, self::ATTEMPTS);
    }

    /**
     * Without this, the first changes of different products block each other: MySQL answers a locking read of a missing
     * row by locking the gap where it would be, and then nobody can add a row there.
     *
     * @return bool whether the product had no level yet
     */
    private function addMissingLevel(Product $product): bool
    {
        if (StockLevel::query()->where('product_id', $product->id)->exists()) {
            return false;
        }

        // "OrIgnore", because inside a longer transaction the check above could miss a level that was just added.
        return StockLevel::query()->insertOrIgnore([
            'id' => (new StockLevel)->newUniqueId(),
            'company_id' => $product->company_id,
            'product_id' => $product->id,
            'quantity' => '0',
            'created_at' => now(),
            'updated_at' => now(),
        ]) === 1;
    }

    private function refuseImpossibleChange(
        Product $product,
        StockReason $reason,
        bool $isFirstChange,
        Number $change,
        Number $before,
        Number $after,
        bool $mayGoBelowZero,
    ): void {
        if (! $product->track_stock && ! in_array($reason, StockReason::AFTER_A_SALE, true)) {
            throw StockChangeRefusedException::notTracked();
        }

        if ($reason === StockReason::OpeningBalance && ! $isFirstChange) {
            throw StockChangeRefusedException::hasHistory();
        }

        // A change upwards is always fine, also when it does not reach zero yet.
        $goesBelowZero = $change->compare(0) < 0 && $after->compare(0) < 0;
        if ($goesBelowZero && ! $mayGoBelowZero && ! $this->currentCompany->get()->allow_negative_stock) {
            throw StockChangeRefusedException::notEnough((string) $before);
        }
    }

    private function addMovement(
        Product $product,
        StockReason $reason,
        Number $change,
        Number $after,
        ?string $note,
        ?User $user,
    ): StockMovement {
        $movement = (new StockMovement)->forceFill([
            'product_id' => $product->id,
            'reason' => $reason,
            'quantity' => (string) $change,
            'level_after' => (string) $after,
            'note' => $note,
            'user_id' => $user?->id,
        ]);
        $movement->save();

        return $movement;
    }
}
