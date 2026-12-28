<?php

namespace App\MyInvois;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Asks LHDN whether a TIN belongs to an ID. Use CheckTin, which keeps the limit:
 * https://sdk.myinvois.hasil.gov.my/einvoicingapi/01-validate-taxpayer-tin/ (read 2026-12-27)
 *
 * The address holds the TIN and the ID, so neither it nor an exception with it may get out of here.
 */
class TaxpayerService
{
    private const PATH = '/api/v1.0/taxpayer/validate/';

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const TIMEOUT_SECONDS = 15;

    // When LHDN is busy, but does not say for how long.
    private const DEFAULT_WAIT_SECONDS = 60;

    /**
     * @throws TooManyChecksException
     */
    public function check(
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] string $tin,
        string $idType,
        #[SensitiveParameter] string $idValue,
    ): TinAnswer {
        try {
            $response = CallLog::around(ApiCall::CheckTin, fn (): Response => Http::withToken($token)
                ->acceptJson()
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TIMEOUT_SECONDS)
                ->withoutRedirecting()
                ->get(ServerAddress::of('api_url').self::PATH.rawurlencode($tin), ['idType' => $idType, 'idValue' => $idValue]));
        } catch (ConnectionException|RequestException) {
            // Not passed on, because the message repeats the address.
            return TinAnswer::Unknown;
        }

        return match ($response->status()) {
            200 => TinAnswer::Match,
            400 => TinAnswer::WrongFormat,
            401 => TinAnswer::TokenRefused,
            404 => TinAnswer::NoMatch,
            429 => throw new TooManyChecksException($this->retryAfter($response)),
            default => TinAnswer::Unknown,
        };
    }

    /**
     * HTTP allows a number of seconds or a date.
     */
    private function retryAfter(Response $response): int
    {
        $value = $response->header('Retry-After');
        if (ctype_digit($value)) {
            $seconds = (int) $value;
        } else {
            $time = strtotime($value);
            $seconds = $time === false ? 0 : $time - Carbon::now()->getTimestamp();
        }

        return $seconds > 0 ? $seconds : self::DEFAULT_WAIT_SECONDS;
    }
}
