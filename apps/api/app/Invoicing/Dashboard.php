<?php

namespace App\Invoicing;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Payment;
use App\Models\SalesDocument;
use App\MyInvois\WaitingInvoices;
use App\Tenancy\CompanyBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The figures of the current company, added up by the database every time. Dates are Malaysian dates, as the documents have them.
 *
 * @phpstan-type Total array{amount: string, invoices: int}
 */
class Dashboard
{
    private const MONTHS = 6;

    private const LATEST = 5;

    private const REFUSED_NOTES = 10;

    private const NOTHING = '0.00';

    // Issued, and neither cancelled nor refused by LHDN.
    private const COUNTED = [
        DocumentStatus::Queued, DocumentStatus::ReconciliationRequired, DocumentStatus::NotSent, DocumentStatus::Submitted, DocumentStatus::Valid,
    ];

    // What InvoiceBalance works out for one invoice, with the sums of withBalanceSums().
    private const BALANCE = 'GREATEST(total_payable + COALESCE(amount_debited, 0) - COALESCE(amount_credited, 0) - COALESCE(amount_paid, 0), 0)';

    /**
     * @return Total
     */
    public function owed(): array
    {
        return $this->totalOf($this->counted());
    }

    /**
     * An invoice without a due date is never overdue.
     *
     * @return Total
     */
    public function overdue(): array
    {
        return $this->totalOf($this->counted()->where('due_date', '<', SalesDocument::today()));
    }

    /**
     * The last months with the current one at the end, and also the months without anything.
     *
     * @return list<array{month: string, sales: string, received: string}>
     */
    public function months(): array
    {
        // From the first day, because a month before the 31st may have no such day.
        $thisMonth = CarbonImmutable::parse(SalesDocument::today())->startOfMonth();
        $firstMonth = $thisMonth->subMonths(self::MONTHS - 1);
        [$from, $until] = [$firstMonth->toDateString(), $thisMonth->endOfMonth()->toDateString()];
        $sales = $this->salesByMonth($from, $until);
        $received = $this->receivedByMonth($from, $until);

        return array_map(function (int $position) use ($firstMonth, $sales, $received): array {
            $month = $firstMonth->addMonths($position)->format('Y-m');

            return ['month' => $month, 'sales' => $sales[$month] ?? self::NOTHING, 'received' => $received[$month] ?? self::NOTHING];
        }, range(0, self::MONTHS - 1));
    }

    /**
     * How many invoices wait for the user, under the names that the filter of the invoice list has for them.
     *
     * @return array<string, int>
     */
    public function needsYou(): array
    {
        $count = fn (DocumentStatus $status): int => SalesDocument::query()->where('status', $status)->count();

        return [
            'needs_attention' => SalesDocument::query()->tap(WaitingInvoices::needingAttention(...))->count(),
            DocumentStatus::Rejected->value => $count(DocumentStatus::Rejected),
            DocumentStatus::Invalid->value => $count(DocumentStatus::Invalid),
            DocumentStatus::Draft->value => $count(DocumentStatus::Draft),
        ];
    }

    /**
     * @return Collection<int, SalesDocument>
     */
    public function latestInvoices(): Collection
    {
        return SalesDocument::query()
            ->with(['customer', 'submissions'])
            ->withBalanceSums()
            ->orderByDesc('id')
            ->limit(self::LATEST)
            ->get();
    }

    /**
     * The newest notes that LHDN refused, and how many there are in all. They have no list of their own to link to.
     *
     * @return array{total: int, latest: Collection<int, SalesDocument>}
     */
    public function refusedNotes(): array
    {
        $refused = SalesDocument::ofAnyType()
            ->where('type', '!=', DocumentType::Invoice)
            ->whereIn('status', [DocumentStatus::Rejected, DocumentStatus::Invalid])
            // The notes of a cancelled invoice no longer change what anybody owes.
            ->whereIn('original_document_id', SalesDocument::query()->where('status', '!=', DocumentStatus::Cancelled)->select('id'));

        return [
            'total' => $refused->count(),
            'latest' => $refused->orderByDesc('id')->limit(self::REFUSED_NOTES)->get(['id', 'type', 'number', 'status']),
        ];
    }

    /**
     * @return CompanyBuilder<SalesDocument>
     */
    private function counted(): CompanyBuilder
    {
        return SalesDocument::query()->whereIn('status', self::COUNTED);
    }

    /**
     * What is left to pay of these invoices, and of how many.
     *
     * @param  CompanyBuilder<SalesDocument>  $invoices
     * @return Total
     */
    private function totalOf(CompanyBuilder $invoices): array
    {
        $balances = $invoices->withBalanceSums();
        $total = SalesDocument::query()
            // Under the name of the table, because the conditions of the model use it.
            ->fromSub($balances, 'sales_documents')
            ->selectRaw('SUM('.self::BALANCE.') AS amount, COUNT(CASE WHEN '.self::BALANCE.' > 0 THEN 1 END) AS invoices')
            ->toBase()
            ->first();

        return ['amount' => $total->amount ?? self::NOTHING, 'invoices' => (int) ($total->invoices ?? 0)];
    }

    /**
     * Before tax. Notes count in the month that they were issued in, and only while their invoice counts.
     *
     * @return array<string, string>
     */
    private function salesByMonth(string $from, string $until): array
    {
        return SalesDocument::ofAnyType()
            ->whereIn('status', self::COUNTED)
            ->whereBetween('issue_date', [$from, $until])
            ->where(fn (Builder $either) => $either
                ->whereNull('original_document_id')
                ->orWhereIn('original_document_id', $this->counted()->select('id')))
            ->selectRaw("DATE_FORMAT(issue_date, '%Y-%m') AS month")
            ->selectRaw('SUM(CASE WHEN type = ? THEN -total_excluding_tax ELSE total_excluding_tax END) AS sales', [DocumentType::CreditNote])
            ->groupBy('month')
            ->toBase()
            ->pluck('sales', 'month')
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function receivedByMonth(string $from, string $until): array
    {
        return Payment::query()
            ->whereNull('voided_at')
            ->whereBetween('paid_on', [$from, $until])
            ->selectRaw("DATE_FORMAT(paid_on, '%Y-%m') AS month, SUM(amount) AS received")
            ->groupBy('month')
            ->toBase()
            ->pluck('received', 'month')
            ->all();
    }
}
