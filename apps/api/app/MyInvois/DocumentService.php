<?php

namespace App\MyInvois;

use App\Enums\DocumentType;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Sends documents to LHDN, looks for them there, asks whether they are valid and cancels them:
 * https://sdk.myinvois.hasil.gov.my/einvoicingapi/02-submit-documents/ (read 2026-12-27)
 * https://sdk.myinvois.hasil.gov.my/einvoicingapi/09-search-documents/ (read 2026-12-27)
 * https://sdk.myinvois.hasil.gov.my/einvoicingapi/06-get-submission/ (read 2026-12-27)
 * https://sdk.myinvois.hasil.gov.my/einvoicingapi/08-get-document-details/ (read 2026-12-27)
 * https://sdk.myinvois.hasil.gov.my/einvoicingapi/03-cancel-document/ (read 2026-12-27)
 */
class DocumentService
{
    private const PATH = '/api/v1.0';

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const TIMEOUT_SECONDS = 15;

    private const MOST_ERRORS = 50;

    // Encryption makes the errors almost twice as long, and all of them must fit into 64 KB.
    private const LONGEST_MESSAGE = 500;

    private const PAGE_SIZE = 100;

    // LHDN looked at the request and refused it. Anything else, such as a timeout, says nothing about the document.
    private const REFUSALS = [400, 403, 413, 422];

    // As long as LHDN allows, and as our column.
    private const LONGEST_REASON = 300;

    // LHDN documents the first one, and the sandbox answered with the second one on 2026-12-28.
    private const IN_PROGRESS = ['in progress', 'InProgress'];

    private const DATE_FORMAT = 'Y-m-d\TH:i:s\Z';

    // MyInvois started in 2024. An earlier time is only how LHDN writes "none".
    private const FIRST_YEAR = 2024;

    public function submit(#[SensitiveParameter] string $token, string $document, string $number): Answer
    {
        try {
            $response = CallLog::around(ApiCall::Submit, fn (): Response => $this->request($token)->post(ServerAddress::of('api_url').self::PATH.'/documentsubmissions/', [
                'documents' => [[
                    'format' => 'JSON',
                    'document' => base64_encode($document),
                    'documentHash' => hash('sha256', $document),
                    'codeNumber' => $number,
                ]],
            ]));
        } catch (ConnectionException) {
            return Answer::unknown();
        }

        return match (true) {
            $response->successful() => $this->outcome($response, $number),
            $response->status() === 401 => Answer::tokenRefused(),
            $response->status() === 429 => Answer::notTaken(BusyWait::seconds($response)),
            // LHDN got the same document shortly before, so an earlier answer was lost. It documents the status only for
            // this, and the sandbox gives a sentence instead of the documented code.
            $response->status() === 422 => Answer::unknown($this->retryAfter($response)),
            in_array($response->status(), self::REFUSALS, true) => Answer::rejected($this->errors($response->json('error'))),
            default => Answer::unknown($this->retryAfter($response)),
        };
    }

    /**
     * Looks for a document by its moment of issue. LHDN can search for a number too, but not with the "-" in ours.
     *
     * @param  list<string>  $otherUuids  documents with the same number from before a correction
     */
    public function find(#[SensitiveParameter] string $token, DocumentType $type, string $number, CarbonInterface $issuedAt, array $otherUuids = []): Answer
    {
        $moment = $issuedAt->toImmutable()->utc();

        try {
            $response = CallLog::around(ApiCall::Search, fn (): Response => $this->request($token)->get(ServerAddress::of('api_url').self::PATH.'/documents/search', [
                'issueDateFrom' => $moment->subSecond()->format(self::DATE_FORMAT),
                'issueDateTo' => $moment->addSecond()->format(self::DATE_FORMAT),
                'invoiceDirection' => 'Sent',
                'documentType' => $type->lhdnCode(),
                'pageSize' => self::PAGE_SIZE,
            ]));
        } catch (ConnectionException) {
            return Answer::unknown();
        }

        if ($response->status() === 401) {
            return Answer::tokenRefused();
        }
        if ($response->status() === 429) {
            return Answer::tooBusyToSearch(BusyWait::seconds($response));
        }
        if (! $response->successful() || ! is_array($response->json('result'))) {
            return Answer::unknown($this->retryAfter($response));
        }

        $isOther = fn (mixed $item): bool => is_array($item) && in_array($item['uuid'] ?? null, $otherUuids, true);
        $found = $this->itemAbout($number, array_filter($response->json('result'), fn (mixed $item): bool => ! $isOther($item)), 'internalId');
        if (is_string($found['uuid'] ?? null)) {
            return Answer::accepted($this->text($found['submissionUid'] ?? null), $found['uuid']);
        }

        // It could be on another page, and "not found" must never be a guess.
        return $response->json('metadata.totalPages') > 1 ? Answer::unknown() : Answer::notFound();
    }

    /**
     * The submission tells the status, and LHDN wants the details to be used only for the reasons.
     *
     * @param  string|null  $submissionUid  null when LHDN never told it
     */
    public function validation(#[SensitiveParameter] string $token, ?string $submissionUid, string $documentUuid): Validation
    {
        if ($submissionUid === null) {
            return $this->details($token, $documentUuid);
        }

        $response = $this->read(ApiCall::SubmissionStatus, $token, '/documentsubmissions/'.rawurlencode($submissionUid), ['pageSize' => self::PAGE_SIZE]);
        if (! $response instanceof Response) {
            return $response;
        }

        $document = $this->itemAbout($documentUuid, $response->json('documentSummary'), 'uuid');
        if ($document === null && in_array($response->json('overallStatus'), self::IN_PROGRESS, true)) {
            return new Validation(ValidationKind::InProgress);
        }
        if (($document['status'] ?? null) !== 'Invalid') {
            return $this->validationIn($document ?? []);
        }

        $details = $this->details($token, $documentUuid);

        return $details->kind === ValidationKind::Unknown
            ? new Validation(ValidationKind::InvalidWithoutReasons, retryAfter: $details->retryAfter, isBusy: $details->isBusy)
            : $details;
    }

    /**
     * Only LHDN's word that it is cancelled counts as that. When in doubt, ask for its status with validation().
     */
    public function cancel(#[SensitiveParameter] string $token, string $documentUuid, string $reason): Cancellation
    {
        try {
            $response = CallLog::around(ApiCall::Cancel, fn (): Response => $this->request($token)->put(
                ServerAddress::of('api_url').self::PATH.'/documents/state/'.rawurlencode($documentUuid).'/state',
                ['status' => 'cancelled', 'reason' => $reason],
            ));
        } catch (ConnectionException) {
            return new Cancellation(CancellationKind::Unclear);
        }

        $status = $response->json('status');

        return match (true) {
            $response->successful() => new Cancellation(
                is_string($status) && strcasecmp($status, 'cancelled') === 0 ? CancellationKind::Cancelled : CancellationKind::Unclear,
            ),
            $response->status() === 401 => new Cancellation(CancellationKind::TokenRefused),
            $response->status() === 429 => new Cancellation(CancellationKind::NotTaken, retryAfter: BusyWait::seconds($response)),
            in_array($response->status(), [...self::REFUSALS, 404], true) => $this->cancelRefusal($response),
            default => new Cancellation(CancellationKind::Unclear),
        };
    }

    private function cancelRefusal(Response $response): Cancellation
    {
        $error = $response->json('error');
        $codes = $this->errorCodes($error);

        return match (true) {
            in_array('OperationPeriodOver', $codes, true) => new Cancellation(CancellationKind::TooLate),
            in_array('ActiveReferencingDocuments', $codes, true) => new Cancellation(CancellationKind::Referenced),
            // LHDN also says this about a document that is cancelled already.
            in_array('IncorrectState', $codes, true) => new Cancellation(CancellationKind::Unclear),
            default => new Cancellation(CancellationKind::Refused, $this->errors($error)[0]['message']),
        };
    }

    private function details(#[SensitiveParameter] string $token, string $documentUuid): Validation
    {
        $response = $this->read(ApiCall::DocumentDetails, $token, '/documents/'.rawurlencode($documentUuid).'/details');
        if (! $response instanceof Response) {
            return $response;
        }

        $document = $response->json();

        return $this->validationIn(is_array($document) && ($document['uuid'] ?? null) === $documentUuid ? $document : []);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return Response|Validation the answer, or what it means that there is none
     */
    private function read(ApiCall $call, #[SensitiveParameter] string $token, string $path, array $query = []): Response|Validation
    {
        try {
            $response = CallLog::around(
                $call, fn (): Response => $this->request($token)->get(ServerAddress::of('api_url').self::PATH.$path, $query),
            );
        } catch (ConnectionException) {
            return new Validation(ValidationKind::Unknown);
        }

        return match (true) {
            $response->successful() => $response,
            $response->status() === 401 => new Validation(ValidationKind::TokenRefused),
            $response->status() === 429 => new Validation(ValidationKind::Unknown, retryAfter: BusyWait::seconds($response), isBusy: true),
            default => new Validation(ValidationKind::Unknown, retryAfter: $this->retryAfter($response)),
        };
    }

    /**
     * @param  array<mixed>  $document
     */
    private function validationIn(array $document): Validation
    {
        $validatedAt = $this->moment($document['dateTimeValidated'] ?? null);

        return match ($document['status'] ?? null) {
            'Submitted' => new Validation(ValidationKind::InProgress),
            'Valid' => new Validation(ValidationKind::Valid, $validatedAt, longId: $this->text($document['longId'] ?? null)),
            'Invalid' => new Validation(ValidationKind::Invalid, $validatedAt, errors: $this->stepErrors($document)),
            'Cancelled' => new Validation(
                ValidationKind::Cancelled,
                cancelledAt: $this->moment($document['cancelDateTime'] ?? null),
                cancelReason: $this->cancelReason($document['documentStatusReason'] ?? null),
            ),
            default => new Validation(ValidationKind::Unknown),
        };
    }

    /**
     * @param  array<mixed>  $document
     * @return list<array{code: string|null, message: string}>
     */
    private function stepErrors(array $document): array
    {
        $steps = data_get($document, 'validationResults.validationSteps');
        $errors = [];
        foreach (is_array($steps) ? $steps : [] as $step) {
            if (is_array($step) && ($step['status'] ?? null) === 'Invalid') {
                $errors = [...$errors, ...$this->errors($step['error'] ?? null)];
            }
        }

        return $errors === [] ? $this->errors(null) : array_slice($errors, 0, self::MOST_ERRORS);
    }

    private function moment(mixed $value): ?CarbonInterface
    {
        // LHDN may add fractions of a second, which are not needed.
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?=(\.\d+)?Z$)/', $value, $matches)) {
            return null;
        }
        $moment = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s', $matches[0], 'UTC');

        return $moment !== null && $moment->year >= self::FIRST_YEAR && $moment->isBefore(now()->addDay()) ? $moment : null;
    }

    private function request(#[SensitiveParameter] string $token): PendingRequest
    {
        return Http::withToken($token)
            ->acceptJson()
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout(self::TIMEOUT_SECONDS)
            ->withoutRedirecting();
    }

    private function outcome(Response $response, string $number): Answer
    {
        $accepted = $this->itemAbout($number, $response->json('acceptedDocuments'), 'invoiceCodeNumber');
        if (is_string($accepted['uuid'] ?? null)) {
            // LHDN's documentation spells it both ways.
            $uid = $response->json('submissionUid') ?? $response->json('submissionUID');

            return Answer::accepted($this->text($uid), $accepted['uuid']);
        }

        $rejected = $this->itemAbout($number, $response->json('rejectedDocuments'), 'invoiceCodeNumber');

        return $rejected !== null ? Answer::rejected($this->errors($rejected['error'] ?? null)) : Answer::unknown();
    }

    /**
     * @return array<mixed>|null
     */
    private function itemAbout(string $number, mixed $items, string $key): ?array
    {
        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && ($item[$key] ?? null) === $number) {
                return $item;
            }
        }

        return null;
    }

    /**
     * LHDN documents the code in the error itself, but the sandbox put it into the details on 2026-12-28.
     *
     * @return list<string|null>
     */
    private function errorCodes(mixed $error): array
    {
        $own = is_array($error) ? $this->text($error['errorCode'] ?? $error['code'] ?? null) : null;

        return [$own, ...array_column($this->errors($error), 'code')];
    }

    /**
     * LHDN documents "errorCode", "error" and "innerError", but the sandbox answered a submission with "code",
     * "message" and "details" on 2026-12-28.
     *
     * @return list<array{code: string|null, message: string}>
     */
    private function errors(mixed $error): array
    {
        $error = is_array($error) ? $error : ['message' => $error];
        // The error itself only names the step, and the ones inside say what is wrong.
        $inner = $error['innerError'] ?? $error['details'] ?? null;
        $inner = is_array($inner) ? array_filter($inner, is_array(...)) : [];
        $errors = array_map(fn (array $item): array => [
            'code' => $this->text($item['errorCode'] ?? $item['code'] ?? null),
            'message' => $this->text($item['error'] ?? $item['message'] ?? null) ?? 'LHDN gave no reason.',
        ], $inner === [] ? [$error] : $inner);

        return array_slice(array_values($errors), 0, self::MOST_ERRORS);
    }

    private function cancelReason(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? mb_substr($value, 0, self::LONGEST_REASON) : null;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? Str::limit($value, self::LONGEST_MESSAGE) : null;
    }

    private function retryAfter(Response $response): int
    {
        return max(0, (int) $response->header('Retry-After'));
    }
}
