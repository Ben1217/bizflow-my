<?php

namespace App\MyInvois;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * How long to leave LHDN alone after it answered 429, "too many requests".
 *
 * LHDN documents a Retry-After header, but the sandbox sent none on 2026-12-28 and named the seconds in its message. The
 * exact words were not saved, so the message is not read and such an answer means the shortest wait.
 */
class BusyWait
{
    public const SHORTEST_SECONDS = 60;

    // The app tries for a day, so a longer wait cannot be meant.
    private const LONGEST_SECONDS = 86_400;

    private const HTTP_DATE = '!D, d M Y H:i:s \G\M\T';

    public static function seconds(Response $response): int
    {
        $asked = self::asked($response->header('Retry-After'));

        return $asked > self::LONGEST_SECONDS ? self::SHORTEST_SECONDS : max(self::SHORTEST_SECONDS, $asked);
    }

    /**
     * HTTP allows a number of seconds or a date.
     */
    private static function asked(string $value): int
    {
        if (ctype_digit($value)) {
            return (int) $value;
        }

        return CarbonImmutable::canBeCreatedFromFormat($value, self::HTTP_DATE)
            ? (int) now()->diffInSeconds(CarbonImmutable::createFromFormat(self::HTTP_DATE, $value, 'UTC'))
            : 0;
    }
}
