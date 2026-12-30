<?php

namespace App\MyInvois;

use App\Enums\AttentionReason;
use App\Enums\DocumentStatus;
use App\Enums\SubmissionProblem;
use App\Enums\SubmissionStatus;
use App\Models\MyInvoisSubmission;
use App\Models\SalesDocument;
use App\Tenancy\CompanyBuilder;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Tells the invoices that wait for LHDN apart: a job goes on with them, their job is lost, or they need the user. An
 * invoice is never lost and in need of the user at once.
 */
class WaitingInvoices
{
    // How late a job may be before it counts as lost.
    private const MINUTES_OF_GRACE = 5;

    // The longest that a lost job waits for the watchdog: the grace, and the five minutes between two runs in routes/console.php.
    public const MINUTES_UNTIL_RESUMED = self::MINUTES_OF_GRACE + 5;

    // A job that was started again gets this long before the next one.
    private const MINUTES_BETWEEN_STARTS = 60;

    // Trying again does not help against these.
    private const PROBLEMS_FOR_THE_USER = [SubmissionProblem::LoginRefused, SubmissionProblem::Unexpected];

    /**
     * The end of the day in which the app tries by itself, or null for an older invoice, where the start is not known.
     */
    public static function deadline(SalesDocument $invoice): ?CarbonInterface
    {
        $start = $invoice->status === DocumentStatus::Submitted ? self::current($invoice)?->answered_at : $invoice->queued_at;

        return $start?->copy()->addDay();
    }

    /**
     * Whether that day is over, for the job that ends then. An older invoice never had such a day.
     */
    public static function hasEnded(SalesDocument $invoice): bool
    {
        return self::deadline($invoice)?->isAfter(now()) === false;
    }

    /**
     * Whether the app stopped because of it, until the user does something.
     */
    public static function isForTheUser(?SubmissionProblem $problem): bool
    {
        return in_array($problem, self::PROBLEMS_FOR_THE_USER, true);
    }

    /**
     * Load the submissions first when there are several invoices. needingAttention() is the same rule for the database.
     */
    public static function attention(SalesDocument $invoice): ?AttentionReason
    {
        if ($invoice->status === DocumentStatus::ReconciliationRequired) {
            return AttentionReason::Reconciliation;
        }
        if (! in_array($invoice->status, [DocumentStatus::Queued, DocumentStatus::Submitted], true)) {
            return null;
        }

        $submission = self::current($invoice);

        return match ($submission?->problem) {
            SubmissionProblem::LoginRefused => AttentionReason::LoginRefused,
            SubmissionProblem::Unexpected => AttentionReason::Unexpected,
            default => self::isOver($invoice) && ! self::isGoingOn($submission) ? AttentionReason::TimedOut : null,
        };
    }

    /**
     * @param  CompanyBuilder<SalesDocument>  $query
     */
    public static function needingAttention(CompanyBuilder $query): void
    {
        $query->where(fn (Builder $any) => $any
            ->where('status', DocumentStatus::ReconciliationRequired)
            ->orWhere(fn (Builder $queued) => $queued
                ->where('status', DocumentStatus::Queued)
                ->where(fn (Builder $either) => $either
                    ->whereHas('submissions', fn (Builder $pending) => self::needsUser($pending, SubmissionStatus::Pending))
                    ->orWhere(fn (Builder $over) => $over
                        ->where(fn (Builder $start) => $start->whereNull('queued_at')->orWhere('queued_at', '<=', now()->subDay()))
                        ->whereDoesntHave('submissions', fn (Builder $pending) => self::goesOn($pending, SubmissionStatus::Pending)))))
            ->orWhere(fn (Builder $submitted) => $submitted
                ->where('status', DocumentStatus::Submitted)
                ->where(fn (Builder $either) => $either
                    ->whereHas('submissions', fn (Builder $accepted) => self::needsUser($accepted, SubmissionStatus::Accepted))
                    ->orWhere(fn (Builder $over) => $over
                        ->whereDoesntHave('submissions', fn (Builder $accepted) => self::newest($accepted, SubmissionStatus::Accepted)
                            ->where('answered_at', '>', now()->subDay()))
                        ->whereDoesntHave('submissions', fn (Builder $accepted) => self::goesOn($accepted, SubmissionStatus::Accepted))))));
    }

    /**
     * Invoices that a job should have gone on with by now.
     *
     * @param  CompanyBuilder<SalesDocument>  $query
     */
    public static function lost(CompanyBuilder $query): void
    {
        $dayAgo = now()->subDay();
        $latest = now()->subMinutes(self::MINUTES_OF_GRACE);

        $query
            ->where(fn (Builder $start) => $start
                ->whereNull('resumed_at')
                ->orWhere('resumed_at', '<=', now()->subMinutes(self::MINUTES_BETWEEN_STARTS)))
            ->where(fn (Builder $either) => $either
                ->where(fn (Builder $queued) => $queued
                    ->where('status', DocumentStatus::Queued)
                    ->where('queued_at', '>', $dayAgo)
                    ->where('queued_at', '<=', $latest)
                    ->whereDoesntHave('submissions', fn (Builder $pending) => self::needsUser($pending, SubmissionStatus::Pending))
                    ->whereDoesntHave('submissions', fn (Builder $pending) => self::goesOn($pending, SubmissionStatus::Pending)))
                ->orWhere(fn (Builder $submitted) => $submitted
                    ->where('status', DocumentStatus::Submitted)
                    ->whereHas('submissions', fn (Builder $accepted) => self::newest($accepted, SubmissionStatus::Accepted)
                        ->where('answered_at', '>', $dayAgo)
                        ->where('answered_at', '<=', $latest))
                    ->whereDoesntHave('submissions', fn (Builder $accepted) => self::needsUser($accepted, SubmissionStatus::Accepted))
                    ->whereDoesntHave('submissions', fn (Builder $accepted) => self::goesOn($accepted, SubmissionStatus::Accepted))));
    }

    /**
     * The attempt that counts now. There is none before the first try, or after the user sends a rejected invoice again.
     */
    private static function current(SalesDocument $invoice): ?MyInvoisSubmission
    {
        return $invoice->submissions->firstWhere(
            'status', $invoice->status === DocumentStatus::Submitted ? SubmissionStatus::Accepted : SubmissionStatus::Pending,
        );
    }

    private static function isOver(SalesDocument $invoice): bool
    {
        return self::deadline($invoice)?->isAfter(now()) !== true;
    }

    /**
     * current() as a condition for the database. An invoice that was corrected can have several accepted attempts.
     *
     * @param  Builder<MyInvoisSubmission>  $query
     * @return Builder<MyInvoisSubmission>
     */
    private static function newest(Builder $query, SubmissionStatus $status): Builder
    {
        return $query->where('status', $status)->whereNotExists(fn (QueryBuilder $newer) => $newer
            ->from('myinvois_submissions', 'newer')
            ->whereColumn('newer.company_id', 'myinvois_submissions.company_id')
            ->whereColumn('newer.sales_document_id', 'myinvois_submissions.sales_document_id')
            ->whereColumn('newer.id', '>', 'myinvois_submissions.id')
            ->where('newer.status', $status));
    }

    /**
     * Whether a try is planned, only just due or running. goesOn() is the same rule for the database.
     */
    private static function isGoingOn(?MyInvoisSubmission $submission): bool
    {
        return $submission?->retry_at?->isAfter(now()->subMinutes(self::MINUTES_OF_GRACE)) === true
            || $submission?->locked_until?->isAfter(now()) === true;
    }

    /**
     * @param  Builder<MyInvoisSubmission>  $query
     */
    private static function goesOn(Builder $query, SubmissionStatus $status): void
    {
        self::newest($query, $status)->where(fn (Builder $either) => $either
            ->where('retry_at', '>', now()->subMinutes(self::MINUTES_OF_GRACE))
            ->orWhere('locked_until', '>', now()));
    }

    /**
     * @param  Builder<MyInvoisSubmission>  $query
     */
    private static function needsUser(Builder $query, SubmissionStatus $status): void
    {
        self::newest($query, $status)->whereIn('problem', self::PROBLEMS_FOR_THE_USER);
    }
}
