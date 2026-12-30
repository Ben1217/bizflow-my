<?php

namespace App\MyInvois;

use Illuminate\Support\Facades\Cache;

/**
 * Counts how often a job waited because LHDN got too many requests. That is no failure, so it must not make the delays of
 * later failures longer. The queue counts every run of a job, so these are counted apart. Without them, for example after
 * the cache was cleared, the delays are only longer.
 */
class BusyWaits
{
    /**
     * @param  string  $name  what the job does, because an invoice is first sent and then checked
     */
    private function __construct(private readonly string $name, private readonly string $invoiceId) {}

    public static function whileSending(string $invoiceId): self
    {
        return new self('waits', $invoiceId);
    }

    public static function whileChecking(string $invoiceId): self
    {
        return new self('check-waits', $invoiceId);
    }

    /**
     * For a new job, where the waits of an earlier one no longer matter.
     */
    public function forget(): void
    {
        Cache::forget($this->key());
    }

    /**
     * @param  int  $seconds  how long LHDN asks to wait
     * @param  int|null  $deadline  the timestamp after which the job ends, if it has one
     * @return int in how many seconds to try again
     */
    public function add(int $seconds, ?int $deadline): int
    {
        // Just past the deadline the job only ends, so LHDN is never asked before the wait is over.
        $delay = $deadline === null ? $seconds : max(0, min($seconds, $deadline - now()->getTimestamp() + 1));
        Cache::put($this->key(), $this->count() + 1, now()->addDay()->addSeconds($delay));

        return $delay;
    }

    /**
     * @param  int  $attempt  how often the job ran, starting with 1
     * @return int how many of those count as a try
     */
    public function triesIn(int $attempt): int
    {
        return max(1, $attempt - $this->count());
    }

    private function count(): int
    {
        return (int) Cache::get($this->key(), 0);
    }

    private function key(): string
    {
        return "myinvois:{$this->name}:{$this->invoiceId}";
    }
}
