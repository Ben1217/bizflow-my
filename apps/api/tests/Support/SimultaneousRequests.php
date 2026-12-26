<?php

namespace Tests\Support;

use App\Auth\DevelopmentActor;
use Closure;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Sends requests that really overlap. Each one runs in its own process, and all of them are stopped at the same row
 * before the first may go on.
 *
 * @phpstan-type SentRequest array{method: string, uri: string, body: array<string, mixed>, headers: array<string, string>}
 * @phpstan-type Answer array{status: int, body: array<string, mixed>, jobs: list<string>}
 */
class SimultaneousRequests
{
    public const DATABASE = 'invoicedesk_test';

    private const SECONDS_TO_START = 30;

    private const SECONDS_TO_FINISH = 60;

    private const MICROSECONDS_BETWEEN_CHECKS = 20_000;

    /**
     * @param  Closure(): mixed  $lock  locks the row that every request needs
     * @param  string  $statement  a part of the SQL that waits for this row
     * @param  list<SentRequest>  $requests
     * @param  bool  $inOrder  whether each request has to wait before the next one starts, which is slower
     * @param  array<string, string>  $env  more settings for the processes
     * @return list<Answer> in the order of the requests
     */
    public static function send(Closure $lock, string $statement, array $requests, bool $inOrder = false, array $env = []): array
    {
        $processes = [];

        try {
            DB::transaction(function () use ($lock, $statement, $requests, $inOrder, $env, &$processes): void {
                $lock();
                foreach ($requests as $request) {
                    $processes[] = self::start($request, $env);
                    if ($inOrder) {
                        self::waitUntilStopped($processes, $statement);
                    }
                }
                self::waitUntilStopped($processes, $statement);
            });

            return array_map(self::answer(...), $processes);
        } finally {
            foreach ($processes as $process) {
                if ($process->running()) {
                    $process->signal(SIGKILL);
                }
            }
        }
    }

    /**
     * @param  SentRequest  $request
     * @param  array<string, string>  $env
     */
    private static function start(array $request, array $env): InvokedProcess
    {
        return Process::path(base_path())
            ->timeout(self::SECONDS_TO_START + self::SECONDS_TO_FINISH)
            ->env([
                'APP_ENV' => 'testing',
                'AUTH_DRIVER' => DevelopmentActor::DRIVER,
                'DB_DATABASE' => self::DATABASE,
                'QUEUE_CONNECTION' => 'sync',
                ...$env,
            ])
            ->start([PHP_BINARY, __DIR__.'/send-request.php', json_encode($request, JSON_THROW_ON_ERROR)]);
    }

    /**
     * @param  list<InvokedProcess>  $processes
     */
    private static function waitUntilStopped(array $processes, string $statement): void
    {
        $deadline = microtime(true) + self::SECONDS_TO_START;
        while (self::countWaiting($statement) < count($processes)) {
            foreach ($processes as $process) {
                if (! $process->running()) {
                    throw new RuntimeException('A request did not wait for the lock: '.$process->output().$process->errorOutput());
                }
            }
            if (microtime(true) > $deadline) {
                throw new RuntimeException('The requests did not all reach the lock in time.');
            }
            usleep(self::MICROSECONDS_BETWEEN_CHECKS);
        }
    }

    /**
     * How many other connections are at this statement now. The row is locked, so none of them can be past it.
     */
    private static function countWaiting(string $statement): int
    {
        return collect(DB::select('SHOW FULL PROCESSLIST'))
            ->filter(fn (object $connection): bool => $connection->db === self::DATABASE
                && str_contains((string) $connection->Info, $statement))
            ->count();
    }

    /**
     * @return Answer
     */
    private static function answer(InvokedProcess $process): array
    {
        $result = $process->wait();
        if (! $result->successful()) {
            throw new RuntimeException('A request crashed: '.$result->output().$result->errorOutput());
        }

        return json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);
    }
}
