<?php

namespace App\Invoicing;

use App\Actions\IssueInvoice;
use App\Enums\IdType;
use App\Models\Company;
use App\Models\Customer;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use App\Models\TaxRate;
use App\Stock\InvoiceStock;
use BcMath\Number;
use Illuminate\Support\Arr;

/**
 * Tells the user what a correction would change, before anything is saved.
 *
 * @phpstan-import-type CorrectionInput from PrepareCorrection
 *
 * @phpstan-type Change array{field: string, before?: mixed, after?: mixed, is_hidden?: true}
 */
class CorrectionPreview
{
    private const TOTALS = ['total_excluding_tax', 'total_tax', 'total_including_tax', 'rounding', 'total_payable'];

    private const LINE_FIELDS = [
        'product_sku', 'description', 'classification_code', 'unit_code', 'quantity', 'unit_price', 'discount', 'tax_name',
        'tax_type_code', 'tax_percentage', 'tax_exemption_reason', 'total',
    ];

    public function __construct(
        private readonly PrepareCorrection $prepareCorrection,
        private readonly InvoiceStock $invoiceStock,
        private readonly UnprintableText $unprintableText,
    ) {}

    /**
     * @param  CorrectionInput  $input
     * @return array<string, mixed>
     *
     * @throws CannotCorrectException
     */
    public function handle(SalesDocument $document, int $version, array $input): array
    {
        $document->refuseUnlessCorrectable($version);
        $correction = $this->prepareCorrection->handle($document, $input);
        $before = $correction->before;
        $after = $correction->after;
        $stock = $this->invoiceStock->changes($after);

        return [
            ...$after->only(self::TOTALS),
            'tax_subtotals' => array_map(fn (TaxSubtotal $subtotal): array => $subtotal->toArray(), $after->taxSubtotals()),
            'changes' => $this->changes($before, $after),
            'lines' => $this->lineChanges($correction),
            'is_reordered' => $this->isReordered($correction->savedLines),
            'stock' => array_map(fn (array $change): array => [
                'product_id' => $change['product']->id,
                'sku' => $change['product']->sku,
                // What comes back, or is taken when negative.
                'change' => (string) $change['held']->sub($change['wanted']),
            ], array_values($stock)),
            'saved_taxes' => $this->olderTaxes($correction),
            'newer_details' => $this->newerDetails($before),
            // As lists, the same as in an answer of the validation. The correction only gets to the stock when the rest is right.
            'problems' => array_map(Arr::wrap(...), $correction->problems === [] ? $this->invoiceStock->shortages($stock) : $correction->problems),
            'warnings' => $this->unprintableText->handle($after, $correction->seller),
        ];
    }

    /**
     * @return list<Change>
     */
    private function changes(SalesDocument $before, SalesDocument $after): array
    {
        return array_values(array_filter([
            $this->change('due_date', $before->due_date?->toDateString(), $after->due_date?->toDateString()),
            ...array_map(
                fn (string $field): ?array => $this->change($field, $before->getAttribute($field), $after->getAttribute($field)),
                ['payment_terms', 'notes', 'round_to_five_sen', ...self::TOTALS],
            ),
            ...$this->partyChanges('customer', IssueInvoice::CUSTOMER_DETAILS, $before->customer_snapshot, $after->customer_snapshot),
            ...$this->partyChanges('company', IssueInvoice::COMPANY_DETAILS, $before->company_snapshot, $after->company_snapshot),
        ]));
    }

    /**
     * @param  list<string>  $fields
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @return list<Change|null>
     */
    private function partyChanges(string $party, array $fields, ?array $before, ?array $after): array
    {
        [$before, $after] = [self::withType($party, $before ?? []), self::withType($party, $after ?? [])];
        $isPersonal = $party === 'company' && (IdType::ofSeller($before)->isPersonal() || IdType::ofSeller($after)->isPersonal());

        return array_map(function (string $field) use ($party, $before, $after, $isPersonal): ?array {
            $change = $this->change("{$party}.{$field}", $before[$field] ?? null, $after[$field] ?? null);
            // The ID number of a person is private, so the page only says that it changes.
            $isHidden = $field === 'id_value' || ($field === 'registration_number' && $isPersonal);

            return $change !== null && $isHidden ? ['field' => $change['field'], 'is_hidden' => true] : $change;
        }, $fields);
    }

    /**
     * Older invoices were saved without the type, and then it is a BRN.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private static function withType(string $party, array $details): array
    {
        return $party === 'company' && $details !== [] ? [...$details, 'registration_type' => IdType::ofSeller($details)->value] : $details;
    }

    /**
     * @return Change|null
     */
    private function change(string $field, mixed $before, mixed $after): ?array
    {
        return $before === $after ? null : ['field' => $field, 'before' => $before, 'after' => $after];
    }

    /**
     * @return list<array<string, mixed>> the lines that change or are new, and then the ones that are removed
     */
    private function lineChanges(PreparedCorrection $correction): array
    {
        // A plain collection, because except() of Eloquent looks at the IDs instead of the keys.
        $saved = $correction->before->lines->keyBy('position')->toBase();
        $changes = [];
        foreach ($correction->after->lines->values() as $index => $line) {
            $position = $correction->savedLines[$index];
            $savedLine = $saved->get($position);
            $fields = $savedLine === null ? [] : array_values(array_filter(array_map(
                fn (string $field): ?array => $this->change($field, $this->valueOf($savedLine, $field), $this->valueOf($line, $field)), self::LINE_FIELDS,
            )));
            if ($savedLine === null || $fields !== []) {
                $changes[] = $this->lineChange($savedLine === null ? 'added' : 'changed', $index + 1, $position, $line, $fields);
            }
        }
        foreach ($saved->except(array_filter($correction->savedLines)) as $position => $line) {
            $changes[] = $this->lineChange('removed', null, (int) $position, $line, []);
        }

        return $changes;
    }

    /**
     * The user knows a product by its code, and not by its ID.
     */
    private function valueOf(SalesDocumentLine $line, string $field): mixed
    {
        return $field === 'product_sku' ? $line->product?->sku : $line->getAttribute($field);
    }

    /**
     * @param  list<Change>  $fields
     * @return array<string, mixed>
     */
    private function lineChange(string $type, ?int $line, ?int $savedLine, SalesDocumentLine $shown, array $fields): array
    {
        return ['type' => $type, 'line' => $line, 'saved_line' => $savedLine, 'description' => $shown->description, 'total' => $shown->total, 'changes' => $fields];
    }

    /**
     * @param  list<int|null>  $savedLines
     */
    private function isReordered(array $savedLines): bool
    {
        $kept = array_values(array_filter($savedLines));
        $sorted = $kept;
        sort($sorted);

        return $kept !== $sorted;
    }

    /**
     * The lines that keep a tax which is not the rate of today.
     *
     * @return list<array<string, mixed>>
     */
    private function olderTaxes(PreparedCorrection $correction): array
    {
        $rates = TaxRate::query()->findMany($correction->after->lines->toBase()->only($correction->keptTaxes)
            ->pluck('tax_rate_id')->filter()->unique()->all())->keyBy('id');
        $older = [];
        foreach ($correction->keptTaxes as $index) {
            $line = $correction->after->lines[$index];
            $saved = LineTax::ofLine($line)?->toArray();
            $today = LineTax::ofRate($rates->get($line->tax_rate_id))?->toArray();
            if ($saved !== $today) {
                $older[] = ['line' => $index + 1, 'saved' => $saved, 'today' => $today];
            }
        }

        return $older;
    }

    /**
     * Which saved details of the same customer and the company are different today. Only the names, because an ID number
     * can be among them.
     *
     * @return array{customer: list<string>, company: list<string>}
     */
    private function newerDetails(SalesDocument $before): array
    {
        $customer = Customer::query()->find($before->customer_id);
        $company = Company::query()->findOrFail($before->company_id);

        return [
            'customer' => $customer === null ? [] : $this->differences('customer', $before->customer_snapshot ?? [], $customer->only(IssueInvoice::CUSTOMER_DETAILS)),
            'company' => $this->differences('company', $before->company_snapshot ?? [], $company->only(IssueInvoice::COMPANY_DETAILS)),
        ];
    }

    /**
     * @param  array<string, mixed>  $saved
     * @param  array<string, mixed>  $today
     * @return list<string>
     */
    private function differences(string $party, array $saved, array $today): array
    {
        $saved = self::withType($party, $saved);

        return array_values(array_filter(array_keys($today), function (string $field) use ($saved, $today): bool {
            $value = $today[$field] instanceof \BackedEnum ? $today[$field]->value : $today[$field];

            return $value !== ($saved[$field] ?? null);
        }));
    }
}
