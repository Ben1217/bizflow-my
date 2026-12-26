<?php

namespace App\MyInvois;

use App\Models\MyInvoisConnection;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Keeps the access token of each company in Redis, where all workers share it. When it runs out, one of them logs in
 * and the others wait for its token.
 */
class AccessTokens
{
    // A token must outlast the work that starts with it, and a queued job may take 60 seconds.
    private const SAFETY_SECONDS = 120;

    // Longer than a login with both secrets can take, so that the lock never ends in the middle of one.
    private const LOCK_SECONDS = 3 * IdentityService::TIMEOUT_SECONDS;

    private const WAIT_SECONDS = 25;

    public function __construct(private readonly IdentityService $identityService) {}

    /**
     * @throws LoginRefusedException
     * @throws MyInvoisUnavailableException
     */
    public function of(MyInvoisConnection $connection): string
    {
        return $this->kept($connection) ?? $this->refresh($connection);
    }

    public function remember(MyInvoisConnection $connection, AccessToken $token): void
    {
        $seconds = $token->secondsToLive - self::SAFETY_SECONDS;
        if ($seconds > 0) {
            $this->store()->put($this->key($connection), Crypt::encryptString($token->value), $seconds);
        }
    }

    public function forget(MyInvoisConnection $connection): void
    {
        $this->store()->forget($this->key($connection));
    }

    public function lockName(MyInvoisConnection $connection): string
    {
        return "{$this->key($connection)}:refresh";
    }

    private function refresh(MyInvoisConnection $connection): string
    {
        try {
            return $this->locks()->lock($this->lockName($connection), self::LOCK_SECONDS)->block(
                self::WAIT_SECONDS,
                // Looks again, because another worker may have logged in while this one waited.
                fn (): string => $this->kept($connection) ?? $this->logIn($connection),
            );
        } catch (LockTimeoutException $exception) {
            throw new MyInvoisUnavailableException('Another login to LHDN took too long.', previous: $exception);
        }
    }

    private function logIn(MyInvoisConnection $connection): string
    {
        try {
            $token = $this->identityService->logIn($connection->client_id, $connection->client_secret_1);
        } catch (LoginRefusedException) {
            Log::warning('LHDN refused the first client secret, so the second one is used.', ['connection' => $connection->id]);
            $token = $this->identityService->logIn($connection->client_id, $connection->client_secret_2);
        }

        $this->remember($connection, $token);
        $connection->forceFill(['last_verified_at' => now()])->save();

        return $token->value;
    }

    private function kept(MyInvoisConnection $connection): ?string
    {
        $kept = $this->store()->get($this->key($connection));

        return is_string($kept) ? Crypt::decryptString($kept) : null;
    }

    /**
     * Changes with the details, so that a login with the old ones that is still running cannot leave its token for
     * the new ones. The encrypted secrets are enough for that, because encrypting again gives another text.
     */
    private function key(MyInvoisConnection $connection): string
    {
        $attributes = $connection->getAttributes();
        $details = [$attributes['client_id'], $attributes['client_secret_1'], $attributes['client_secret_2']];

        return "myinvois:token:{$connection->id}:".hash('sha256', implode('|', $details));
    }

    private function store(): Repository
    {
        return Cache::store(config('myinvois.token_store'));
    }

    private function locks(): LockProvider
    {
        $store = $this->store()->getStore();

        return $store instanceof LockProvider ? $store : throw new LogicException('MYINVOIS_TOKEN_STORE must support locks.');
    }
}
