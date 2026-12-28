<?php

namespace App\Jobs;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * A job that ends a day after it was queued, or earlier when it takes over from a lost one.
 */
trait TriesForADay
{
    // With a default and as a plain number, because jobs that are already in the queue do not have it.
    public ?int $deadline = null;

    public function until(CarbonInterface $deadline): static
    {
        $this->deadline = $deadline->getTimestamp();

        return $this;
    }

    public function retryUntil(): CarbonInterface
    {
        return $this->deadline === null ? now()->addDay() : Carbon::createFromTimestamp($this->deadline);
    }
}
