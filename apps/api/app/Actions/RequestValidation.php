<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Jobs\FetchValidationResult;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\MyInvois\CannotCancelException;
use App\MyInvois\CannotSendException;
use App\MyInvois\RedisUnavailableException;
use RedisException;

/**
 * Asks LHDN for the result of an invoice, credit note or debit note at once, because the user wants to know it. Without one the app goes on asking by itself. A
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
     * @throws RedisUnavailableException
     */
    public function handle(SalesDocument $invoice): SalesDocument
    {
        if ($invoice->status === DocumentStatus::Submitted) {
            if (! MyInvoisConnection::query()->exists()) {
                throw CannotSendException::notConnected();
            }

            $this->askForResult($invoice);
        } elseif ($invoice->status === DocumentStatus::Valid) {
            $this->askWhetherCancelled($invoice);
        }

        return $invoice->refresh()->load($invoice::SHOWN_RELATIONS);
    }

    private function askForResult(SalesDocument $invoice): void
    {
        try {
            $delay = $this->checkValidation->handle($invoice->id);
            if ($delay !== null) {
                FetchValidationResult::dispatch($invoice->company_id, $invoice->id)->delay($delay);
            }
        } catch (RedisException $exception) {
            report($exception);

            match ($this->checkValidation->leaveToWatchdog($invoice->id)) {
                true => throw RedisUnavailableException::checkedLater($invoice->type),
                false => throw RedisUnavailableException::notCheckedAgain($invoice->type),
                null => null,
            };
        }
    }

    private function askWhetherCancelled(SalesDocument $invoice): void
    {
        try {
            $isCancelled = $this->settleCancellation->handle($invoice) ?? throw CannotCancelException::notChecked($invoice->type);
        } catch (RedisException $exception) {
            report($exception);

            throw RedisUnavailableException::validNotChecked($invoice->type);
        }
        if (! $isCancelled) {
            $this->settleCancellation->forgetOldRequest($invoice->id);
        }
    }
}
