<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Jobs\FetchValidationResult;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\MyInvois\CannotCancelException;
use App\MyInvois\CannotSendException;
use App\MyInvois\QueueUnavailableException;
use Throwable;

/**
 * Asks LHDN for the result at once, because the user wants to know it. Without one the app goes on asking by itself. A
 * valid invoice may be cancelled at LHDN meanwhile, and only the user asks about that.
 */
class RequestValidation
{
    public function __construct(
        private readonly CheckValidation $checkValidation,
        private readonly SettleCancellation $settleCancellation,
    ) {}

    /**
     * @throws CannotSendException
     * @throws CannotCancelException
     * @throws QueueUnavailableException
     */
    public function handle(SalesDocument $invoice): SalesDocument
    {
        if ($invoice->status === DocumentStatus::Submitted) {
            if (! MyInvoisConnection::query()->exists()) {
                throw CannotSendException::notConnected();
            }

            $delay = $this->checkValidation->handle($invoice->id);
            if ($delay !== null) {
                $this->queueNextCheck($invoice, $delay);
            }
        } elseif ($invoice->status === DocumentStatus::Valid) {
            $isCancelled = $this->settleCancellation->handle($invoice) ?? throw CannotCancelException::notChecked();
            if (! $isCancelled) {
                $this->settleCancellation->forgetOldRequest($invoice->id);
            }
        }

        return $invoice->refresh()->load(SalesDocument::SHOWN_RELATIONS);
    }

    /**
     * LHDN was asked by now, so when this fails only the next check is missing.
     */
    private function queueNextCheck(SalesDocument $invoice, int $delay): void
    {
        try {
            FetchValidationResult::dispatch($invoice->company_id, $invoice->id)->delay($delay);
        } catch (Throwable $exception) {
            report($exception);

            match ($this->checkValidation->leaveToWatchdog($invoice->id)) {
                true => throw QueueUnavailableException::checkedLater(),
                false => throw QueueUnavailableException::notCheckedAgain(),
                null => null,
            };
        }
    }
}
