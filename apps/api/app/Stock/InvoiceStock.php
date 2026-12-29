<?php

namespace App\Stock;

use App\Actions\ChangeStock;
use App\Enums\StockReason;
use App\Models\Product;
use App\Models\SalesDocument;
use App\Models\StockMovement;
use App\Models\User;
use BcMath\Number;

/**
 * The stock that belongs to an invoice. Call it while the invoice is locked, or another request could change it too.
 */
class InvoiceStock
{
    // Only the app writes these, and it notes the number of the invoice. A change by hand has other reasons, so it never
    // counts, whatever its note says.
    private const REASONS = [StockReason::Sale, StockReason::SaleCancelled];

    public function __construct(private readonly ChangeStock $changeStock) {}

    /**
     * Gives back what the invoice still holds, also of a product that is no longer tracked or on its lines.
     */
    public function returnAll(SalesDocument $invoice, ?User $user): void
    {
        foreach ($this->heldBy($invoice) as $productId => $quantity) {
            $product = Product::query()->findOrFail($productId);
            $this->changeStock->handle($product, StockReason::SaleCancelled, $quantity, $invoice->number, $user);
        }
    }

    /**
     * What the invoice took and did not give back, by product. It comes from the movements and not from the lines, because
     * a product may not have been tracked back then.
     *
     * @return array<string, numeric-string>
     */
    private function heldBy(SalesDocument $invoice): array
    {
        /** @var array<string, numeric-string> $held MySQL answers decimals as text */
        $held = StockMovement::query()
            ->where('note', $invoice->number)
            ->whereIn('reason', self::REASONS)
            ->groupBy('product_id')
            ->selectRaw('product_id, -SUM(quantity) AS held')
            // Always in the same order, so that two invoices with the same products cannot wait for each other.
            ->orderBy('product_id')
            ->pluck('held', 'product_id')
            ->all();

        return array_filter($held, fn (string $quantity): bool => (new Number($quantity))->compare(0) > 0);
    }
}
