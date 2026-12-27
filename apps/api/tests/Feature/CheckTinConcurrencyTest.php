<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\User;
use App\MyInvois\AccessTokens;
use App\MyInvois\TinCheckLimit;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;
use Tests\Support\SimultaneousRequests;

// Not RefreshDatabase: the requests run in other processes, which only see what is committed.
uses(DatabaseTruncation::class);

// The rows of the last test stay behind, so whatever runs next has to start from a fresh database.
afterAll(function () {
    RefreshDatabaseState::$migrated = false;
});

const TIN_CHECKS_AT_ONCE = 15;

test('all workers together ask LHDN at most 12 times a minute', function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER, 'myinvois.token_store' => 'redis']);
    $company = Company::factory()->create(COMPANY_DETAILS);
    User::factory()->create(['email' => DevelopmentActor::EMAIL])->companies()->attach($company, ['role' => CompanyRole::Owner]);
    $customer = customerIn($company, CUSTOMER_DETAILS);
    currentCompany()->set($company);
    $connection = MyInvoisConnection::factory()->create();
    $log = (string) tempnam(sys_get_temp_dir(), 'lhdn');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = Process::env(['LOGIN_LOG' => $log, 'PHP_CLI_SERVER_WORKERS' => '4'])
        ->start([PHP_BINARY, '-S', $address, base_path('tests/Support/identity-server.php')]);
    $request = json_encode([
        'method' => 'POST', 'uri' => "/api/companies/{$company->id}/customers/{$customer->id}/check-tin", 'headers' => [], 'body' => [],
    ], JSON_THROW_ON_ERROR);

    try {
        $results = Process::pool(function (Pool $pool) use ($request, $address): void {
            foreach (range(1, TIN_CHECKS_AT_ONCE) as $ignored) {
                $pool->path(base_path())->timeout(90)->env([
                    'APP_ENV' => 'testing', 'AUTH_DRIVER' => DevelopmentActor::DRIVER, 'DB_DATABASE' => SimultaneousRequests::DATABASE,
                    'MYINVOIS_TOKEN_STORE' => 'redis',
                    'MYINVOIS_IDENTITY_URL' => "http://{$address}", 'MYINVOIS_API_URL' => "http://{$address}",
                ])->command([PHP_BINARY, base_path('tests/Support/send-request.php'), $request]);
            }
        })->start()->wait()->collect();

        $answers = $results->map(fn ($result): array => json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR))->all();
        expect(statuses($answers))->toBe([200 => 12, 429 => 3])
            ->and(substr_count((string) file_get_contents($log), "check\n"))->toBe(12);
    } finally {
        $server->signal(SIGKILL);
        app(AccessTokens::class)->forget($connection->fresh());
        app(TinCheckLimit::class)->forget($connection);
        unlink($log);
    }
});
