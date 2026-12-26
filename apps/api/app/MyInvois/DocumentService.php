<?php

namespace App\MyInvois;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Sends documents to LHDN and looks for them there:
 * https://sdk.myinvois.hasil.gov.my/einvoicingapi/02-submit-documents/ (read 2026-12-27)
 * https://sdk.myinvois.hasil.gov.my/einvoicingapi/09-search-documents/ (read 2026-12-27)
 */
class DocumentService
{
    private const PATH = '/api/v1.0';

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const TIMEOUT_SECONDS = 15;

    private const MOST_ERRORS = 50;

    private const LONGEST_MESSAGE = 1000;

    private const PAGE_SIZE = 100;

    private const INVOICE = '01';

    // LHDN looked at the request and refused it. Anything else, such as a timeout, says nothing about the document.
    private const REFUSALS = [400, 403, 413, 422];

    private const DATE_FORMAT = 'Y-m-d\TH:i:s\Z';

    public function submit(#[SensitiveParameter] string $token, string $document, string $number): Answer
    {
        try {
            $response = $this->request($token)->post(ServerAddress::of('api_url').self::PATH.'/documentsubmissions/', [
                'documents' => [[
                    'format' => 'JSON',
                    'document' => base64_encode($document),
                    'documentHash' => hash('sha256', $document),
                    'codeNumber' => $number,
                ]],
            ]);
        } catch (ConnectionException) {
            return Answer::unknown();
        }

        return match (true) {
            $response->successful() => $this->outcome($response, $number),
            $response->status() === 401 => Answer::tokenRefused(),
            $response->status() === 429 => Answer::notTaken($this->retryAfter($response)),
            // LHDN got the same document shortly before, so an earlier answer was lost.
            $response->status() === 422 && $response->json('error.errorCode') === 'DuplicateSubmission' => Answer::unknown($this->retryAfter($response)),
            in_array($response->status(), self::REFUSALS, true) => Answer::rejected($this->errors($response->json('error'))),
            default => Answer::unknown($this->retryAfter($response)),
        };
    }

    /**
     * Looks for a document by its moment of issue. LHDN can search for a number too, but not with the "-" in ours.
     */
    public function find(#[SensitiveParameter] string $token, string $number, CarbonInterface $issuedAt): Answer
    {
        $moment = $issuedAt->toImmutable()->utc();

        try {
            $response = $this->request($token)->get(ServerAddress::of('api_url').self::PATH.'/documents/search', [
                'issueDateFrom' => $moment->subSecond()->format(self::DATE_FORMAT),
                'issueDateTo' => $moment->addSecond()->format(self::DATE_FORMAT),
                'invoiceDirection' => 'Sent',
                'documentType' => self::INVOICE,
                'pageSize' => self::PAGE_SIZE,
            ]);
        } catch (ConnectionException) {
            return Answer::unknown();
        }

        if ($response->status() === 401) {
            return Answer::tokenRefused();
        }
        if (! $response->successful() || ! is_array($response->json('result'))) {
            return Answer::unknown($this->retryAfter($response));
        }

        $found = $this->itemAbout($number, $response->json('result'), 'internalId');
        if (is_string($found['uuid'] ?? null)) {
            return Answer::accepted($this->text($found['submissionUid'] ?? null), $found['uuid']);
        }

        // It could be on another page, and "not found" must never be a guess.
        return $response->json('metadata.totalPages') > 1 ? Answer::unknown() : Answer::notFound();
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
     * @return list<array{code: string|null, message: string}>
     */
    private function errors(mixed $error): array
    {
        $error = is_array($error) ? $error : [];
        // The error itself only names the step, and the ones inside say what is wrong.
        $inner = is_array($error['innerError'] ?? null) ? array_filter($error['innerError'], is_array(...)) : [];
        $errors = array_map(fn (array $item): array => [
            'code' => $this->text($item['errorCode'] ?? null),
            'message' => $this->text($item['error'] ?? null) ?? 'LHDN gave no reason.',
        ], $inner === [] ? [$error] : $inner);

        return array_slice(array_values($errors), 0, self::MOST_ERRORS);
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
