<?php

namespace App\Invoicing;

use App\Actions\CalculateInvoice;
use App\Enums\DocumentStatus;
use App\Models\SalesDocument;
use App\Models\SalesDocumentLine;
use App\Models\TaxRate;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates, replaces, copies and deletes drafts. The input is what SaveInvoiceRequest accepted.
 *
 * @phpstan-type LineInput array{product_id: ?string, description: ?string, classification_code: ?string,
 *     unit_code: ?string, quantity: numeric-string, unit_price: numeric-string, discount: numeric-string,
 *     tax_rate_id: ?string}
 * @phpstan-type InvoiceInput array{customer_id: ?string, due_date: ?string, payment_terms: ?string, notes: ?string,
 *     round_to_five_sen: bool, lines: list<LineInput>}
 */
class DraftInvoices
{
    // MySQL cancels one of two transactions that wait for each other, and trying again is then enough.
    private const ATTEMPTS = 3;

    private const ENTERED_ON_LINES = [
        'product_id', 'description', 'classification_code', 'unit_code', 'quantity', 'unit_price', 'discount', 'tax_rate_id',
    ];

    // The largest amount that fits the columns.
    private const LARGEST_AMOUNT = '9999999999999.99';

    // The server clock is in UTC, which is still on the day before during the Malaysian morning.
    private const TIME_ZONE = 'Asia/Kuala_Lumpur';

    public function __construct(private readonly CalculateInvoice $calculateInvoice) {}

    /**
     * @param  InvoiceInput  $input
     */
    public function create(array $input, User $user): SalesDocument
    {
        return DB::transaction(
            fn (): SalesDocument => $this->save((new SalesDocument)->forceFill(['created_by' => $user->id]), $input),
            self::ATTEMPTS,
        );
    }

    /**
     * @param  InvoiceInput  $input
     *
     * @throws DraftConflictException
     */
    public function update(SalesDocument $document, int $version, array $input): SalesDocument
    {
        return DB::transaction(function () use ($document, $version, $input): SalesDocument {
            $draft = $this->lockDraft($document, $version);

            return $this->save($draft->forceFill(['version' => $version + 1]), $input);
        }, self::ATTEMPTS);
    }

    /**
     * @throws DraftConflictException
     */
    public function delete(SalesDocument $document, int $version): void
    {
        // The database deletes the lines together with the draft.
        DB::transaction(fn () => $this->lockDraft($document, $version)->delete(), self::ATTEMPTS);
    }

    /**
     * Makes a new draft of any invoice, also of an issued one. The amounts follow the tax rates as they are now.
     */
    public function duplicate(SalesDocument $document, User $user): SalesDocument
    {
        return DB::transaction(function () use ($document, $user): SalesDocument {
            // Read again in here, so that a save at the same moment cannot mix old and new lines in the copy.
            $original = SalesDocument::query()->with('lines')->findOrFail($document->id);
            $today = now(self::TIME_ZONE)->toDateString();

            return $this->save(
                (new SalesDocument)->forceFill(['created_by' => $user->id, 'issue_date' => $today]),
                [...$this->inputOf($original), 'due_date' => $original->due_date === null ? null : $today],
            );
        }, self::ATTEMPTS);
    }

    /**
     * What the user entered to get this document.
     *
     * @return InvoiceInput
     */
    private function inputOf(SalesDocument $document): array
    {
        /** @var InvoiceInput $input the columns were saved from this shape */
        $input = [
            ...$document->only(['customer_id', 'payment_terms', 'notes', 'round_to_five_sen']),
            'due_date' => $document->due_date?->toDateString(),
            'lines' => $document->lines->map(fn (SalesDocumentLine $line): array => $line->only(self::ENTERED_ON_LINES))->all(),
        ];

        return $input;
    }

    /**
     * Locked, so that of two saves with the same version the second one sees the new version and is refused.
     */
    private function lockDraft(SalesDocument $document, int $version): SalesDocument
    {
        $draft = SalesDocument::query()->lockForUpdate()->findOrFail($document->id);

        if ($draft->status !== DocumentStatus::Draft) {
            throw DraftConflictException::notDraft();
        }
        if ($draft->version !== $version) {
            throw DraftConflictException::staleVersion();
        }

        return $draft;
    }

    /**
     * @param  InvoiceInput  $input
     */
    private function save(SalesDocument $draft, array $input): SalesDocument
    {
        $taxRates = TaxRate::query()->findMany(array_filter(array_column($input['lines'], 'tax_rate_id')))->keyBy('id');
        $amounts = $this->calculate($input, $taxRates);
        $this->refuseImpossibleAmounts($amounts);

        $draft->fill(Arr::except($input, 'lines'))->forceFill([
            'total_excluding_tax' => (string) $amounts->totalExcludingTax,
            'total_tax' => (string) $amounts->totalTax,
            'total_including_tax' => (string) $amounts->totalIncludingTax,
            'rounding' => (string) $amounts->rounding,
            'total_payable' => (string) $amounts->totalPayable,
        ])->save();
        $this->saveLines($draft, $this->rows($draft, $input['lines'], $amounts, $taxRates));

        return $draft->load(SalesDocument::SHOWN_RELATIONS);
    }

    /**
     * @param  InvoiceInput  $input
     * @param  Collection<int|string, TaxRate>  $taxRates
     */
    private function calculate(array $input, Collection $taxRates): InvoiceAmounts
    {
        $lines = array_map(function (array $line) use ($taxRates): InvoiceLine {
            $taxRate = $taxRates->get($line['tax_rate_id']);

            return new InvoiceLine(
                quantity: $line['quantity'],
                unitPrice: $line['unit_price'],
                discount: $line['discount'],
                taxType: $taxRate?->tax_type_code,
                percentage: $taxRate?->percentage,
            );
        }, $input['lines']);

        return $this->calculateInvoice->handle($lines, $input['round_to_five_sen']);
    }

    /**
     * @throws ValidationException
     */
    private function refuseImpossibleAmounts(InvoiceAmounts $amounts): void
    {
        $errors = [];
        foreach ($amounts->lines as $index => $line) {
            if ($line->gross > self::LARGEST_AMOUNT || $line->total > self::LARGEST_AMOUNT) {
                $errors["lines.{$index}.quantity"] = 'The amount of this line is too large.';
            } elseif ($line->discount > $line->gross) {
                $errors["lines.{$index}.discount"] = "The discount cannot be more than the line amount of RM {$line->gross}.";
            }
        }
        if ($errors === [] && ($amounts->totalIncludingTax > self::LARGEST_AMOUNT || $amounts->totalPayable > self::LARGEST_AMOUNT)) {
            $errors['lines'] = 'The total of this invoice is too large.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  list<LineInput>  $lines
     * @param  Collection<int|string, TaxRate>  $taxRates
     * @return list<array<string, mixed>>
     */
    private function rows(SalesDocument $draft, array $lines, InvoiceAmounts $amounts, Collection $taxRates): array
    {
        return array_map(function (array $line, int $index) use ($draft, $amounts, $taxRates): array {
            $taxRate = $taxRates->get($line['tax_rate_id']);

            return [
                ...$line,
                ...$amounts->lines[$index]->toArray(),
                'company_id' => $draft->company_id,
                'sales_document_id' => $draft->id,
                'position' => $index + 1,
                'tax_name' => $taxRate?->name,
                'tax_type_code' => $taxRate?->tax_type_code,
                'tax_percentage' => $taxRate?->percentage,
                'tax_exemption_reason' => $taxRate?->exemption_reason,
            ];
        }, $lines, array_keys($lines));
    }

    /**
     * Reuses the saved lines instead of deleting them all, so an autosave only writes the lines that changed.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function saveLines(SalesDocument $draft, array $rows): void
    {
        $saved = $draft->lines()->get();

        foreach ($saved->take(count($rows)) as $index => $line) {
            $line->forceFill($rows[$index])->save();
        }

        SalesDocumentLine::query()->whereKey($saved->skip(count($rows))->modelKeys())->delete();
        SalesDocumentLine::query()->fillAndInsert(array_slice($rows, $saved->count()));
    }
}
