<?php

namespace App\Actions;

use App\Enums\DocumentStatus;
use App\Jobs\FetchValidationResult;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\MyInvois\CannotSendException;

/**
 * Asks LHDN for the result at once, because the user wants to know it. Without one the app goes on asking by itself.
 */
class RequestValidation
{
    public function __construct(private readonly CheckValidation $checkValidation) {}

    /**
     * @throws CannotSendException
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
        }

        return $invoice->refresh()->load(SalesDocument::SHOWN_RELATIONS);
    }
}
