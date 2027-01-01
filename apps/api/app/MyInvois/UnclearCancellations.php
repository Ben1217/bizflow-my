<?php

namespace App\MyInvois;

use App\Enums\DocumentStatus;
use App\Enums\SubmissionStatus;
use App\Models\SalesDocument;
use App\Tenancy\CompanyBuilder;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The valid invoices, credit notes and debit notes that LHDN was asked to cancel without a clear answer: which ones the app still checks, when it
 * asks LHDN again, when it warns the user and when it stops.
 */
class UnclearCancellations
{
    // The action in the audit log that ends the checks of a request.
    public const STOPPED = 'cancel_check_stopped';

    private const LONGEST_WAIT_SECONDS = 3600;

    private const WARNING_HOURS = 12;

    // LHDN may be down just before the deadline, and its answer still matters after that.
    private const HOURS_AFTER_DEADLINE = 24;

    /**
     * @param  CompanyBuilder<SalesDocument>  $query
     */
    public static function waiting(CompanyBuilder $query): void
    {
        $query
            ->where('status', DocumentStatus::Valid)
            ->where('cancel_requested_at', '<=', now()->subSeconds(SalesDocument::SECONDS_TO_CANCEL))
            ->whereNotExists(fn (QueryBuilder $stopped) => $stopped
                ->from('audit_logs')
                ->whereColumn('audit_logs.company_id', 'sales_documents.company_id')
                ->whereColumn('audit_logs.subject_type', 'sales_documents.type')
                ->whereColumn('audit_logs.subject_id', 'sales_documents.id')
                ->whereColumn('audit_logs.created_at', '>=', 'sales_documents.cancel_requested_at')
                ->where('audit_logs.action', self::STOPPED));
    }

    /**
     * The ones to ask LHDN about now. The accepted submission has the time of the next check.
     *
     * @param  CompanyBuilder<SalesDocument>  $query
     */
    public static function due(CompanyBuilder $query): void
    {
        self::waiting($query);
        $accepted = fn (Builder $submission) => $submission->where('status', SubmissionStatus::Accepted);

        $query
            ->whereHas('submissions', $accepted)
            ->whereDoesntHave('submissions', fn (Builder $planned) => $accepted($planned)->where('retry_at', '>', now()));
    }

    /**
     * As long as the request is old, so the checks come at 2, 4, 8 minutes and so on, and then every hour.
     */
    public static function secondsToWait(SalesDocument $document): int
    {
        $age = (int) ($document->cancel_requested_at?->diffInSeconds(now()) ?? 0);

        return max(SalesDocument::SECONDS_TO_CANCEL, min($age, self::LONGEST_WAIT_SECONDS));
    }

    /**
     * Whether the user should know by now that there is still no answer. At once when the deadline is not known.
     */
    public static function needsWarning(SalesDocument $document): bool
    {
        return $document->cancellableUntil()?->subHours(self::WARNING_HOURS)->isAfter(now()) !== true;
    }

    public static function isOver(SalesDocument $document): bool
    {
        // LHDN found it valid before the request, so without a known deadline this is never too early.
        $deadline = $document->cancellableUntil() ?? $document->cancel_requested_at?->copy()->addHours(SalesDocument::HOURS_TO_CANCEL);

        return $deadline instanceof CarbonInterface && ! $deadline->addHours(self::HOURS_AFTER_DEADLINE)->isAfter(now());
    }
}
