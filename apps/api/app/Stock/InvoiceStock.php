<?php

namespace App\Stock;

use App\Actions\ChangeStock;
use App\Enums\StockReason;
use App\Models\Product;
use App\Models\SalesDocument;
use App\Models\StockMovement;
use App\Models\User;
use BcMath\Number;
use Illuminate\Validation\ValidationException;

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
     * Takes what the lines say, or refuses with every shortage.
     *
     * @throws ValidationException
     */
    public function take(SalesDocument $invoice, string $number, User $user): void
    {
        $shortages = [];
        foreach ($this->sales($invoice) as ['product' => $product, 'quantity' => $quantity, 'index' => $index]) {
            try {
                $this->changeStock->handle($product, StockReason::Sale, (string) $quantity, $number, $user);
            } catch (StockChangeRefusedException $exception) {
                // Goes on, to find every shortage. The exception below then undoes all changes.
                $shortages["lines.{$index}.quantity"] = 'Line '.($index + 1).": {$exception->getMessage()}";
            }
        }

        if ($shortages !== []) {
            throw ValidationException::withMessages($shortages);
        }
    }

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

    /**
     * What to take from the stock, once for each product that tracks it.
     *
     * @return array<string, array{product: Product, quantity: Number, index: int}> the index is of its first line
     */
    private function sales(SalesDocument $invoice): array
    {
        $sales = [];
        foreach ($invoice->lines->values() as $index => $line) {
            $product = $line->product;
            if ($product === null || ! $product->track_stock) {
                continue;
            }
            $sale = $sales[$product->id] ?? ['product' => $product, 'quantity' => new Number(0), 'index' => $index];
            $sales[$product->id] = [...$sale, 'quantity' => $sale['quantity']->add($line->quantity)];
        }

        // Always in the same order, so that two invoices with the same products cannot wait for each other.
        ksort($sales, SORT_STRING);

        return $sales;
    }
}
