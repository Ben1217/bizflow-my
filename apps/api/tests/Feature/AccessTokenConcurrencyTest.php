<?php

use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\MyInvois\AccessTokens;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Tests\Support\SimultaneousRequests;

// Not RefreshDatabase: the workers are other processes, which only see what is committed.
uses(DatabaseTruncation::class);

// The rows of the last test stay behind, so whatever runs next has to start from a fresh database.
afterAll(function () {
    RefreshDatabaseState::$migrated = false;
});

const WORKERS = 8;

const SECONDS_TO_BE_READY = 60;

function waitFor(Closure $condition): void
{
    $deadline = microtime(true) + SECONDS_TO_BE_READY;
    while (! $condition()) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('It took too long.');
        }
        usleep(20_000);
    }
}

test('many workers that need a token at once log in only once, through the real Redis', function () {
    config(['myinvois.token_store' => 'redis']);
    $company = Company::factory()->create();
    currentCompany()->set($company);
    $connection = MyInvoisConnection::factory()->create();
    $tokens = app(AccessTokens::class);
    $log = (string) tempnam(sys_get_temp_dir(), 'logins');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);

    $server = Process::env(['LOGIN_LOG' => $log])->start([PHP_BINARY, '-S', $address, base_path('tests/Support/identity-server.php')]);
    $workers = [];

    try {
        waitFor(fn (): bool => ($probe = @fsockopen('tcp://'.$address)) !== false && fclose($probe));

        // Held until every worker is about to ask, so that none of them can finish before the others start.
        $lock = Cache::store('redis')->lock($tokens->lockName($connection), SECONDS_TO_BE_READY * 2);
        expect($lock->get())->toBeTrue();
        foreach (range(1, WORKERS) as $worker) {
            $workers[] = Process::path(base_path())->timeout(SECONDS_TO_BE_READY * 2)->env([
                'APP_ENV' => 'testing', 'DB_DATABASE' => SimultaneousRequests::DATABASE,
                'MYINVOIS_TOKEN_STORE' => 'redis', 'MYINVOIS_IDENTITY_URL' => "http://{$address}",
            ])->start([PHP_BINARY, 'tests/Support/request-token.php', $company->id]);
        }
        waitFor(fn (): bool => collect($workers)->every(fn (InvokedProcess $worker): bool => str_contains($worker->output(), 'ready')));
        expect(file_get_contents($log))->toBe('');
        $lock->release();

        $answers = array_map(fn (InvokedProcess $worker): string => $worker->wait()->throw()->output(), $workers);

        expect(array_unique($answers))->toHaveCount(1)
            ->and($answers[0])->toMatch('/^ready\ntoken-[0-9a-f]{16}$/')
            ->and(file_get_contents($log))->toBe("login\n");
    } finally {
        foreach ([$server, ...$workers] as $process) {
            if ($process->running()) {
                $process->signal(SIGKILL);
            }
        }
        $tokens->forget($connection->fresh());
        Cache::store('redis')->lock($tokens->lockName($connection))->forceRelease();
        unlink($log);
    }
});
