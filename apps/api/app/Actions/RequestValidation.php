<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Jobs\FetchValidationResult;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\MyInvois\CannotCancelException;
use App\MyInvois\CannotSendException;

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
     */
    public function handle(SalesDocument $invoice): SalesDocument
    {
        if ($invoice->status === DocumentStatus::Submitted) {
            if (! MyInvoisConnection::query()->exists()) {
                throw CannotSendException::notConnected();
            }

            $delay = $this->checkValidation->handle($invoice->id);
            if ($delay !== null) {
                FetchValidationResult::dispatch($invoice->company_id, $invoice->id)->delay($delay);
            }
        } elseif ($invoice->status === DocumentStatus::Valid) {
            $isCancelled = $this->settleCancellation->handle($invoice) ?? throw CannotCancelException::notChecked();
            if (! $isCancelled) {
                $this->settleCancellation->forgetOldRequest($invoice->id);
            }
        }

        return $invoice->refresh()->load(SalesDocument::SHOWN_RELATIONS);
    }
}
