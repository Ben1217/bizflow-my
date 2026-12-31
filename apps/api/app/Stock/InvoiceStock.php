<?php

namespace App\Stock;

use App\Actions\ChangeStock;
use App\Enums\StockReason;
use App\Invoicing\NoteRefusedException;
use App\Invoicing\PrintedNumber;
use App\Models\CreditNote;
use App\Models\Product;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\User;
use App\Tenancy\CurrentCompany;
use BcMath\Number;
use Illuminate\Validation\ValidationException;

/**
 * The stock that belongs to an invoice. Call it while the invoice is locked, or another request could change it too.
 *
 * The index of a change is the one of the first line with the product.
 *
 * @phpstan-type StockChange array{product: Product, held: Number, wanted: Number, index: int}
 */
class InvoiceStock
{
    // Only the app writes these, and it notes the number of the invoice or credit note. A change by hand has other
    // reasons, so it never counts, whatever its note says.
    private const REASONS = StockReason::OF_DOCUMENTS;

    public function __construct(
        private readonly ChangeStock $changeStock,
        private readonly CurrentCompany $currentCompany,
    ) {}

    /**
     * Takes what the lines say, or refuses with every shortage.
     *
     * @throws ValidationException
     */
    public function take(SalesDocument $invoice, string $number, User $user): void
    {
        $shortages = [];
        foreach ($this->sales($invoice) as ['product' => $product, 'quantity' => $quantity, 'index' => $index]) {
            $shortages = [...$shortages, ...$this->sell($product, $quantity, $index, $number, $user)];
        }

        $this->refuseIfAny($shortages);
    }

    /**
     * Gives back what the invoice still holds, and takes what its corrected lines say, or refuses with every shortage.
     *
     * @throws ValidationException
     */
    public function replace(SalesDocument $invoice, User $user): void
    {
        $shortages = [];
        foreach ($this->changes($invoice) as ['product' => $product, 'held' => $held, 'wanted' => $wanted, 'index' => $index]) {
            if ($held->compare(0) > 0) {
                $this->changeStock->handle($product, StockReason::SaleCancelled, (string) $held, $invoice->number, $user);
            }
            if ($wanted->compare(0) > 0) {
                $shortages = [...$shortages, ...$this->sell($product, $wanted, $index, (string) $invoice->number, $user)];
            }
        }

        $this->refuseIfAny($shortages);
    }

    /**
     * What replace() would do. A product with the same quantity is left out, so that correcting only an address cannot
     * fail because the product ran out.
     *
     * @return array<string, StockChange> by product
     */
    public function changes(SalesDocument $invoice): array
    {
        $sales = $this->sales($invoice);
        $held = $this->heldBy($invoice);
        $others = Product::query()->findMany(array_keys(array_diff_key($held, $sales)))->keyBy('id');
        $changes = [];
        foreach (array_keys($sales + $held) as $productId) {
            $change = [
                'product' => $sales[$productId]['product'] ?? $others->findOrFail($productId),
                'held' => new Number($held[$productId] ?? '0'),
                'wanted' => $sales[$productId]['quantity'] ?? new Number(0),
                'index' => $sales[$productId]['index'] ?? 0,
            ];
            if ($change['held']->compare($change['wanted']) !== 0) {
                $changes[$productId] = $change;
            }
        }

        // Always in the same order, so that two invoices with the same products cannot wait for each other.
        ksort($changes, SORT_STRING);

        return $changes;
    }

    /**
     * What replace() would refuse as the stock is now, without changing anything.
     *
     * @param  array<string, StockChange>  $changes  from changes()
     * @return array<string, string>
     */
    public function shortages(array $changes): array
    {
        if ($this->currentCompany->get()->allow_negative_stock) {
            return [];
        }

        $levels = StockLevel::query()->whereIn('product_id', array_keys($changes))->pluck('quantity', 'product_id');
        $shortages = [];
        foreach ($changes as $productId => ['held' => $held, 'wanted' => $wanted, 'index' => $index]) {
            $available = $held->add($levels[$productId] ?? '0');
            if ($wanted->compare(0) > 0 && $wanted->compare($available) > 0) {
                $shortages[] = $this->shortage($index, StockChangeRefusedException::notEnough((string) $available));
            }
        }

        return array_merge(...$shortages);
    }

    /**
     * @return array<string, string> the message when there is not enough
     */
    private function sell(Product $product, Number $quantity, int $index, string $number, User $user): array
    {
        try {
            $this->changeStock->handle($product, StockReason::Sale, (string) $quantity, $number, $user);
        } catch (StockChangeRefusedException $exception) {
            // The caller goes on, to find every shortage. Its exception then undoes all changes.
            return $this->shortage($index, $exception);
        }

        return [];
    }

    /**
     * @return array<string, string>
     */
    private function shortage(int $index, StockChangeRefusedException $exception): array
    {
        return ["lines.{$index}.quantity" => 'Line '.($index + 1).": {$exception->getMessage()}"];
    }

    /**
     * @param  array<string, string>  $shortages
     */
    private function refuseIfAny(array $shortages): void
    {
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
     * Returns the goods of a credit note that came back, but never more than the invoice still holds. It holds nothing
     * of a product that was not tracked when it was sold.
     */
    public function returnGoods(SalesDocument $invoice, CreditNote $note, User $user): void
    {
        $held = $this->heldBy($invoice);
        $returned = $note->lines()->where('goods_returned', true)->whereNotNull('product_id')->get()->groupBy('product_id');
        foreach (array_intersect_key($held, $returned->all()) as $productId => $quantity) {
            $cameBack = $returned[$productId]->reduce(
                fn (Number $sum, SalesDocumentLine $line): Number => $sum->add($line->quantity), new Number(0),
            );
            $product = Product::query()->findOrFail($productId);
            $this->changeStock->handle($product, StockReason::GoodsReturned, (string) min($cameBack, new Number($quantity)), $note->number, $user);
        }
    }

    /**
     * What takeBackGoods() would refuse as the stock is now, without changing anything.
     *
     * @throws NoteRefusedException
     */
    public function refuseIfGoodsAreGone(CreditNote $note): void
    {
        $added = $this->added([$note->number]);
        if ($added === [] || $this->currentCompany->get()->allow_negative_stock) {
            return;
        }

        $levels = StockLevel::query()->whereIn('product_id', array_keys($added))->pluck('quantity', 'product_id');
        $gone = array_filter($added, fn (string $quantity, string $id): bool => (new Number($quantity))->compare($levels[$id] ?? '0') > 0, ARRAY_FILTER_USE_BOTH);
        if ($gone !== []) {
            $products = Product::query()->findMany(array_keys($gone))->keyBy('id');

            throw NoteRefusedException::goodsAreGone(array_map(
                fn (string $quantity, string $id): string => $this->goneMessage($products->findOrFail($id), $quantity, $levels[$id] ?? '0'),
                $gone,
                array_keys($gone),
            ));
        }
    }

    /**
     * Undoes returnGoods(), or refuses with every product that is short. The exception then undoes all changes.
     *
     * @param  bool  $isCertain  whether it happens even when the stock goes below zero, because LHDN has cancelled the note
     *
     * @throws NoteRefusedException
     */
    public function takeBackGoods(CreditNote $note, bool $isCertain, ?User $user): void
    {
        $shortages = [];
        foreach ($this->added([$note->number]) as $productId => $quantity) {
            $product = Product::query()->findOrFail($productId);
            try {
                $this->changeStock->handle($product, StockReason::ReturnCancelled, $quantity, $note->number, $user, mayGoBelowZero: $isCertain);
            } catch (StockChangeRefusedException $exception) {
                $shortages[] = $this->goneMessage($product, $quantity, (string) $exception->level);
            }
        }

        if ($shortages !== []) {
            throw NoteRefusedException::goodsAreGone($shortages);
        }
    }

    private function goneMessage(Product $product, string $cameBack, string $level): string
    {
        return "{$product->name} ({$product->sku}): ".PrintedNumber::quantity($cameBack).' came back, and the current level is '
            .PrintedNumber::quantity($level).'.';
    }

    /**
     * What the invoice took and neither it nor its credit notes gave back, by product. It comes from the movements and not
     * from the lines, because a product may not have been tracked back then.
     *
     * @return array<string, numeric-string>
     */
    private function heldBy(SalesDocument $invoice): array
    {
        return $this->moved([$invoice->number, ...$invoice->creditNotes->pluck('number')], '-SUM(quantity)');
    }

    /**
     * What these documents added to the stock and did not take out again, by product.
     *
     * @param  list<string|null>  $numbers
     * @return array<string, numeric-string>
     */
    private function added(array $numbers): array
    {
        return $this->moved($numbers, 'SUM(quantity)');
    }

    /**
     * @param  array<string|null>  $numbers
     * @param  literal-string  $sum
     * @return array<string, numeric-string>
     */
    private function moved(array $numbers, string $sum): array
    {
        /** @var array<string, numeric-string> $moved MySQL answers decimals as text */
        $moved = StockMovement::query()
            ->whereIn('note', $numbers)
            ->whereIn('reason', self::REASONS)
            ->groupBy('product_id')
            ->selectRaw("product_id, {$sum} AS moved")
            // Always in the same order, so that two documents with the same products cannot wait for each other.
            ->orderBy('product_id')
            ->pluck('moved', 'product_id')
            ->all();

        return array_filter($moved, fn (string $quantity): bool => (new Number($quantity))->compare(0) > 0);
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
