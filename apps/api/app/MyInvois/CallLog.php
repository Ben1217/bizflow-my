<?php

namespace App\MyInvois;

use App\Models\MyInvoisApiLog;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

/**
 * Notes each call to LHDN: which one, the status and how long it took. The address and the body stay out of it, because
 * they hold personal details, tokens and secrets.
 */
class CallLog
{
    private const NANOSECONDS_PER_MILLISECOND = 1_000_000;

    /**
     * @param  Closure(): Response  $send
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public static function around(ApiCall $call, Closure $send): Response
    {
        $startedAt = hrtime(true);

        try {
            $response = $send();
        } catch (ConnectionException|RequestException $exception) {
            self::add($call, null, $startedAt);

            throw $exception;
        }
        self::add($call, $response->status(), $startedAt);

        return $response;
    }

    private static function add(ApiCall $call, ?int $status, int $startedAt): void
    {
        $duration = intdiv(hrtime(true) - $startedAt, self::NANOSECONDS_PER_MILLISECOND);

        // LHDN has the request by now, so trouble with the log must not change what follows.
        rescue(fn () => (new MyInvoisApiLog)->forceFill([
            'call_name' => $call, 'http_status' => $status, 'duration_ms' => $duration,
        ])->save());
    }
}
