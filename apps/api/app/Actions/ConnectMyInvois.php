<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\User;
use App\MyInvois\AccessToken;
use App\MyInvois\AccessTokens;
use App\MyInvois\IdentityService;
use App\MyInvois\LoginRefusedException;
use App\MyInvois\MyInvoisUnavailableException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Saves what a company logs in to LHDN with, once LHDN has accepted both secrets. It replaces earlier details.
 */
class ConnectMyInvois
{
    private const SECRET_REFUSED = 'LHDN did not accept this client secret.';

    public function __construct(
        private readonly IdentityService $identityService,
        private readonly AccessTokens $accessTokens,
    ) {}

    /**
     * @param  array{client_id: string, client_secret_1: string, client_secret_2: string}  $details
     *
     * @throws MyInvoisUnavailableException
     * @throws ValidationException
     */
    public function handle(Company $company, #[SensitiveParameter] array $details, User $user): MyInvoisConnection
    {
        // Before the transaction, so that no row stays locked while LHDN takes its time.
        $token = $this->verify($details);
        $replaced = MyInvoisConnection::query()->first();
        $connection = $this->save($company, $details, $user);

        // The connection is saved by now, so trouble with the tokens is no reason to say that it failed.
        rescue(function () use ($replaced, $connection, $token): void {
            if ($replaced !== null) {
                $this->accessTokens->forget($replaced);
            }
            $this->accessTokens->remember($connection, $token);
        });

        return $connection;
    }

    /**
     * @param  array{client_id: string, client_secret_1: string, client_secret_2: string}  $details
     */
    private function verify(#[SensitiveParameter] array $details): AccessToken
    {
        $tokens = [];
        foreach (['client_secret_1', 'client_secret_2'] as $field) {
            try {
                $tokens[$field] = $this->identityService->logIn($details['client_id'], $details[$field]);
            } catch (LoginRefusedException) {
                // Goes on, because only both answers together tell a wrong secret from a wrong client ID.
            }
        }

        if ($tokens === []) {
            throw ValidationException::withMessages(['client_id' => 'LHDN did not accept this client ID with these client secrets.']);
        }

        return match (false) {
            isset($tokens['client_secret_1']) => throw ValidationException::withMessages(['client_secret_1' => self::SECRET_REFUSED]),
            isset($tokens['client_secret_2']) => throw ValidationException::withMessages(['client_secret_2' => self::SECRET_REFUSED]),
            default => $tokens['client_secret_1'],
        };
    }

    /**
     * @param  array{client_id: string, client_secret_1: string, client_secret_2: string}  $details
     */
    private function save(Company $company, #[SensitiveParameter] array $details, User $user): MyInvoisConnection
    {
        return DB::transaction(function () use ($company, $details, $user): MyInvoisConnection {
            // Locks the company, because there may be no connection to lock yet.
            Company::query()->lockForUpdate()->findOrFail($company->id);

            $connection = MyInvoisConnection::query()->first() ?? new MyInvoisConnection;
            $connection->forceFill([...$details, 'last_verified_at' => now()])->save();
            AuditLog::ofMyInvoisConnection('connected', $connection, $user);

            // A secret that stays the same keeps its old encrypted text in the database, and AccessTokens needs that one.
            return $connection->refresh();
        });
    }
}
