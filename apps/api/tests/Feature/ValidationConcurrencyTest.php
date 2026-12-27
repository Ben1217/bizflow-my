<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\DocumentStatus;
use App\Enums\SubmissionStatus;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\MyInvoisSubmission;
use App\Models\User;
use App\MyInvois\AccessTokens;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\Support\SimultaneousRequests;

// Not RefreshDatabase: the requests run in other processes, which only see what is committed.
uses(DatabaseTruncation::class);

// The rows of the last test stay behind, so whatever runs next has to start from a fresh database.
afterAll(function () {
    RefreshDatabaseState::$migrated = false;
});

const CHECKS_AT_ONCE = 6;

test('results that arrive at the same moment are saved and logged once', function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER, 'myinvois.token_store' => 'redis']);
    $company = Company::factory()->create(COMPANY_DETAILS);
    $user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $user->companies()->attach($company, ['role' => CompanyRole::Owner]);
    $invoice = issuedIn($company);
    currentCompany()->set($company);
    $connection = MyInvoisConnection::factory()->create();
    (new MyInvoisSubmission)->forceFill([
        'sales_document_id' => $invoice->id, 'status' => SubmissionStatus::Accepted, 'issued_at' => now(), 'answered_at' => now(),
        'submission_uid' => 'SUBMISSION1', 'document_uuid' => 'DOCUMENT-SUBMISSION1',
    ])->save();
    $invoice->forceFill(['status' => DocumentStatus::Submitted])->save();
    $log = (string) tempnam(sys_get_temp_dir(), 'lhdn');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = Process::env(['LOGIN_LOG' => $log, 'PHP_CLI_SERVER_WORKERS' => '4'])
        ->start([PHP_BINARY, '-S', $address, base_path('tests/Support/identity-server.php')]);

    try {
        // Each request has its answer from LHDN when it waits for the invoice.
        $answers = SimultaneousRequests::send(
            fn () => DB::table('sales_documents')->where('id', $invoice->id)->lockForUpdate()->first(),
            'limit 1 for update',
            array_fill(0, CHECKS_AT_ONCE, [
                'method' => 'POST', 'uri' => "/api/companies/{$company->id}/invoices/{$invoice->id}/check", 'headers' => [], 'body' => [],
            ]),
            env: ['MYINVOIS_TOKEN_STORE' => 'redis', 'MYINVOIS_IDENTITY_URL' => "http://{$address}", 'MYINVOIS_API_URL' => "http://{$address}"],
        );

        expect(statuses($answers))->toBe([200 => CHECKS_AT_ONCE])
            ->and(substr_count((string) file_get_contents($log), "check\n"))->toBe(CHECKS_AT_ONCE)
            ->and(DB::table('sales_documents')->value('status'))->toBe('valid')
            ->and(DB::table('audit_logs')->where('action', 'valid')->count())->toBe(1);
    } finally {
        $server->signal(SIGKILL);
        app(AccessTokens::class)->forget($connection->fresh());
        unlink($log);
    }
});
