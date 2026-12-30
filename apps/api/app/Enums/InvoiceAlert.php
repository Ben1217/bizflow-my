<?php

namespace App\Enums;

/**
 * What the user gets an email about, because the invoice is not valid and the app needs them to go on.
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

    public function label(): string
    {
        return match ($this) {
            self::Invalid => 'Invalid',
            self::Rejected => 'Rejected',
            self::Reconciliation => 'Reconciliation Required',
            self::LoginRefused => 'Login refused',
            self::Unexpected => 'Stopped by a mistake in the app',
            self::TimedOut => 'Stopped after a day',
        };
    }

    public function advice(): string
    {
        return match ($this) {
            self::Invalid => 'LHDN found mistakes in this invoice. Open it to see the reasons and to correct it. It keeps its number.',
            self::Rejected => 'This invoice was refused. Open it to see the reasons and to correct it. It keeps its number.',
            self::Reconciliation => 'The app could not find out whether LHDN received this invoice. LHDN may already have it, so do not issue it again. '
                .'The app may still be searching for it. Open the invoice to see how it stands.',
            self::LoginRefused => 'LHDN refused the login details of this company, so the app stopped. Replace them on the page MyInvois connection, and then '
                .'open the invoice to go on. Do not issue it again.',
            self::Unexpected => 'Something went wrong in the app, so it stopped with this invoice. Open the invoice to try again. Do not issue it again, '
                .'because LHDN may already have it.',
            self::TimedOut => 'The app tried for a day and got no result from LHDN, so it stopped. Open the invoice to try again. Do not issue it again, '
                .'because LHDN may already have it.',
        };
    }
}
