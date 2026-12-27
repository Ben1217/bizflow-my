<?php

namespace App\MyInvois;

use App\Models\MyInvoisConnection;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use LogicException;

/**
 * LHDN counts the TIN checks of each client ID, and treats too many as an attack. So all users and workers share one
 * limit, far below the 60 a minute that LHDN allows, because its test environment allows fewer.
 *
 * Laravel's RateLimiter is not enough here: when several workers start at the same moment, one of them can set its
 * counter back to 1, see CheckTinConcurrencyTest.
 */
class TinCheckLimit
{
    private const MOST = 12;

    private const WINDOW_SECONDS = 60;

    // Only a few reads and writes happen under the lock.
    private const LOCK_SECONDS = 5;

    private const RETRY_WHEN_LOCKED_SECONDS = 1;

    /**
     * Counts one check, unless there were too many in the last minute or LHDN asked to wait.
     *
     * @throws TooManyChecksException
     */
    public function take(MyInvoisConnection $connection): void
    {
        $this->whileLocked($connection, function () use ($connection): void {
            $now = Carbon::now()->getTimestamp();
            $pausedUntil = $this->pausedUntil($connection);
            if ($pausedUntil > $now) {
                throw new TooManyChecksException($pausedUntil - $now);
            }

            $recent = array_values(array_filter(
                (array) $this->store()->get($this->key($connection), []),
                fn (int $time): bool => $time > $now - self::WINDOW_SECONDS,
            ));
            if (count($recent) >= self::MOST) {
                throw new TooManyChecksException($recent[0] + self::WINDOW_SECONDS - $now);
            }

            $this->store()->put($this->key($connection), [...$recent, $now], self::WINDOW_SECONDS);
        });
    }

    /**
     * Stops all checks, because LHDN asked for it. A longer pause that is already there stays.
     */
    public function pause(MyInvoisConnection $connection, int $seconds): void
    {
        $this->whileLocked($connection, function () use ($connection, $seconds): void {
            $until = Carbon::now()->getTimestamp() + $seconds;
            if ($until > $this->pausedUntil($connection)) {
                $this->store()->put($this->pauseKey($connection), $until, $seconds);
            }
        });
    }

    public function forget(MyInvoisConnection $connection): void
    {
        $this->store()->forget($this->key($connection));
        $this->store()->forget($this->pauseKey($connection));
    }

    /**
     * @param  callable(): void  $work
     */
    private function whileLocked(MyInvoisConnection $connection, callable $work): void
    {
        try {
            $this->locks()->lock("{$this->key($connection)}:lock", self::LOCK_SECONDS)->block(self::LOCK_SECONDS, $work);
        } catch (LockTimeoutException) {
            throw new TooManyChecksException(self::RETRY_WHEN_LOCKED_SECONDS);
        }
    }

    private function pausedUntil(MyInvoisConnection $connection): int
    {
        return (int) $this->store()->get($this->pauseKey($connection), 0);
    }

    /**
     * By client ID and not by company, because two companies can use the same one.
     */
    private function key(MyInvoisConnection $connection): string
    {
        return 'myinvois:tin-checks:'.hash('sha256', $connection->client_id);
    }

    private function pauseKey(MyInvoisConnection $connection): string
    {
        return "{$this->key($connection)}:pause";
    }

    /**
     * The same store as the tokens, because all workers share it.
     */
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
