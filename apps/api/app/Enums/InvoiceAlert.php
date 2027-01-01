<?php

namespace App\Enums;

use App\Models\SalesDocument;
use Carbon\CarbonInterface;

/**
 * What the user gets an email about, because the invoice or note is not valid or not cancelled, and the app needs them to go on.
 */
enum InvoiceAlert: string
{
    case Invalid = 'invalid';
    case Rejected = 'rejected';
    case Reconciliation = 'needs_reconciliation';
    case LoginRefused = 'login_refused';
    case Unexpected = 'unexpected';
    // The app tried for a day.
    case TimedOut = 'timed_out';
    // LHDN gave no clear answer to a request to cancel, and it turned out that it did not do it.
    case NotCancelled = 'not_cancelled';
    // There is still no clear answer, and the time to cancel runs out.
    case CancellationUnclear = 'cancel_unclear';
    // There never was one, and the app stopped asking.
    case CancellationNotConfirmed = 'cancel_not_confirmed';
    // It is cancelled after all, for somebody who got one of the two above.
    case Cancelled = 'cancelled';

    public const ABOUT_CANCELLING = [self::NotCancelled, self::CancellationUnclear, self::CancellationNotConfirmed, self::Cancelled];

    /**
     * Whether it leaves open if LHDN cancelled the document.
     */
    public function isUncertain(): bool
    {
        return in_array($this, [self::CancellationUnclear, self::CancellationNotConfirmed], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Invalid => 'Invalid',
            self::Rejected => 'Rejected',
            self::Reconciliation => 'Reconciliation Required',
            self::LoginRefused => 'Login refused',
            self::Unexpected => 'Stopped by a mistake in the app',
            self::TimedOut => 'Stopped after a day',
            self::NotCancelled => 'Not cancelled',
            self::CancellationUnclear => 'Cancellation still unclear',
            self::CancellationNotConfirmed => 'Cancellation never confirmed',
            self::Cancelled => 'Cancelled',
        };
    }

    /**
     * @param  CarbonInterface|null  $cancellableUntil  the end of the 72 hours, when it is known
     * @param  string|null  $originalNumber  of the invoice that a note belongs to
     */
    public function advice(DocumentType $type, ?CarbonInterface $cancellableUntil = null, ?string $originalNumber = null): string
    {
        $noun = $type->noun();
        // Only an invoice can be corrected.
        $next = $type === DocumentType::Invoice
            ? 'Open it to see the reasons and to correct it. It keeps its number.'
            : 'Open it to see the reasons. Cancel it, and then issue a new one. Until you cancel it, it still counts in the app.';

        return match ($this) {
            self::Invalid => "LHDN found mistakes in this {$noun}. {$next}",
            self::Rejected => "This {$noun} was refused. {$next}",
            self::Reconciliation => "The app could not find out whether LHDN received this {$noun}. LHDN may already have it, so do not issue it again. "
                ."The app may still be searching for it. Open the {$noun} to see how it stands.",
            self::LoginRefused => 'LHDN refused the login details of this company, so the app stopped. Replace them on the page MyInvois connection, and then '
                ."open the {$noun} to go on. Do not issue it again.",
            self::Unexpected => "Something went wrong in the app, so it stopped with this {$noun}. Open the {$noun} to try again. Do not issue it again, "
                .'because LHDN may already have it.',
            self::TimedOut => "The app tried for a day and got no result from LHDN, so it stopped. Open the {$noun} to try again. Do not issue it again, "
                .'because LHDN may already have it.',
            self::NotCancelled => "LHDN did not cancel this {$noun}, so it is still valid. ".self::nextAfterNotCancelled($type, $cancellableUntil, $originalNumber),
            self::CancellationUnclear => "LHDN was asked to cancel this {$noun}, but has given no clear answer yet. It may be cancelled there, or still be "
                ."valid. The app goes on checking by itself. You can also open the {$noun} and use \"Check with LHDN\". "
                .self::nextWhileUnclear($type, $cancellableUntil, $originalNumber),
            self::CancellationNotConfirmed => "LHDN was asked to cancel this {$noun}, but never gave a clear answer. It may be cancelled there, or still be "
                ."valid. The app no longer checks by itself. Open the {$noun} and use \"Check with LHDN\". If it is still valid, "
                .self::remedy($type, $originalNumber),
            self::Cancelled => "LHDN has now confirmed that this {$noun} is cancelled. You do not need to do anything else. "
                .'Do not issue a '.self::opposite($type)->noun().($type === DocumentType::Invoice ? ' for it.' : ' to reverse it.'),
        };
    }

    private static function nextAfterNotCancelled(DocumentType $type, ?CarbonInterface $until, ?string $originalNumber): string
    {
        return match (true) {
            $until === null => 'If it should be cancelled, open it and cancel it again soon. '.self::rule($type),
            $until->isPast() => 'LHDN allowed cancelling until '.self::shown($until).', so '.self::remedy($type, $originalNumber, 'now '),
            default => 'If it should be cancelled, open it and cancel it again before '.self::shown($until).'. LHDN does not allow it after that.',
        };
    }

    private static function nextWhileUnclear(DocumentType $type, ?CarbonInterface $until, ?string $originalNumber): string
    {
        return match (true) {
            $until === null => self::rule($type).' If a check shows that it is still valid, cancel it again soon.',
            $until->isPast() => 'LHDN allowed cancelling until '.self::shown($until).'. If a check shows that it is still valid, '.self::remedy($type, $originalNumber),
            default => 'LHDN allows cancelling until '.self::shown($until).'. If a check shows that it is still valid, cancel it again before then.',
        };
    }

    private static function rule(DocumentType $type): string
    {
        return "LHDN allows cancelling only for 72 hours after it found the {$type->noun()} valid.";
    }

    /**
     * What to do when it is valid and can no longer be cancelled.
     */
    private static function remedy(DocumentType $type, ?string $originalNumber, string $now = ''): string
    {
        $note = self::opposite($type)->noun();
        $original = 'the original invoice'.($originalNumber === null ? '' : ", {$originalNumber}");

        return $type === DocumentType::Invoice
            ? "this invoice {$now}needs a {$note} instead."
            : "it can no longer be cancelled. To reverse it, issue a {$note} for the same amount against {$original}.";
    }

    /**
     * The note that undoes a document.
     */
    private static function opposite(DocumentType $type): DocumentType
    {
        return $type === DocumentType::CreditNote ? DocumentType::DebitNote : DocumentType::CreditNote;
    }

    private static function shown(CarbonInterface $moment): string
    {
        return $moment->copy()->setTimezone(SalesDocument::TIME_ZONE)->format('j M Y, g:i a').' (Malaysian time)';
    }
}
