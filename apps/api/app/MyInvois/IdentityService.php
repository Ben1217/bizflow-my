<?php

namespace App\MyInvois;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Logs in to LHDN, which allows 12 logins a minute. Use AccessTokens to call its other services:
 * https://sdk.myinvois.hasil.gov.my/api/07-login-as-taxpayer-system/ (read 2026-12-27)
 */
class IdentityService
{
    public const TIMEOUT_SECONDS = 10;

    private const CONNECT_TIMEOUT_SECONDS = 5;

    // The other errors are about the request itself, and not about the details of the company.
    private const REFUSALS = ['invalid_client', 'invalid_grant', 'unauthorised_client', 'unauthorized_client'];

    /**
     * @throws LoginRefusedException
     * @throws MyInvoisUnavailableException
     */
    public function logIn(string $clientId, #[SensitiveParameter] string $clientSecret): AccessToken
    {
        try {
            $response = CallLog::around(ApiCall::Login, fn (): Response => Http::asForm()
                ->acceptJson()
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TIMEOUT_SECONDS)
                // Following a redirect would send the secret to another address.
                ->withoutRedirecting()
                ->post(ServerAddress::of('identity_url').'/connect/token', [
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'grant_type' => 'client_credentials',
                    'scope' => 'InvoicingAPI',
                ]));
        } catch (ConnectionException $exception) {
            throw new MyInvoisUnavailableException('LHDN could not be reached to log in.', previous: $exception);
        }

        return $this->token($response);
    }

    private function token(Response $response): AccessToken
    {
        if ($response->clientError() && in_array($response->json('error'), self::REFUSALS, true)) {
            throw new LoginRefusedException;
        }

        if ($response->status() === 429) {
            throw new MyInvoisUnavailableException('LHDN gets too many logins.', busyFor: BusyWait::seconds($response));
        }

        $token = $response->json('access_token');
        $secondsToLive = $response->json('expires_in');
        if ($response->status() !== 200 || ! is_string($token) || $token === '' || ! is_int($secondsToLive)) {
            // Without the body, which could hold a token.
            throw new MyInvoisUnavailableException("LHDN answered a login with status {$response->status()} and no usable token.");
        }

        return new AccessToken($token, $secondsToLive);
    }
}
