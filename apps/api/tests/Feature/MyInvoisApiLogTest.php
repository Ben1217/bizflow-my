<?php

use App\Enums\DocumentType;
use App\Models\Company;
use App\Models\MyInvoisApiLog;
use App\MyInvois\AnswerKind;
use App\MyInvois\DocumentService;
use App\MyInvois\IdentityService;
use App\MyInvois\LoginRefusedException;
use App\MyInvois\TaxpayerService;
use App\MyInvois\TinAnswer;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

// None of these may ever be in the log.
const PRIVATE_VALUES = ['secret-1', 'token-1', 'C2584563222', '900101015555', 'DOCUMENT1', 'SUBMISSION1', 'INV-000001', 'Wrong goods', 'customer@example.test'];

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    $this->company = Company::factory()->create();
    $this->run = fn (Closure $call): mixed => currentCompany()->runFor($this->company, $call);
    $this->calls = [
        'login' => fn () => app(IdentityService::class)->logIn('client-1', 'secret-1'),
        'check_tin' => fn () => app(TaxpayerService::class)->check('token-1', 'C2584563222', 'NRIC', '900101015555'),
        'submit' => fn () => app(DocumentService::class)->submit('token-1', '{"email":"customer@example.test"}', 'INV-000001'),
        'search' => fn () => app(DocumentService::class)->find('token-1', DocumentType::Invoice, 'INV-000001', now()),
        'submission_status' => fn () => app(DocumentService::class)->validation('token-1', 'SUBMISSION1', 'DOCUMENT1'),
        'document_details' => fn () => app(DocumentService::class)->validation('token-1', null, 'DOCUMENT1'),
        'cancel' => fn () => app(DocumentService::class)->cancel('token-1', 'DOCUMENT1', 'Wrong goods'),
    ];
});

test('every call to LHDN is logged with its name, status and time, and nothing private', function (string $name) {
    Http::fake(fn () => Http::response(['error' => 'Bad: customer@example.test'], 418));

    rescue(fn () => ($this->run)($this->calls[$name]), report: false);

    $row = DB::table('myinvois_api_logs')->sole();
    expect($row)->toMatchObject(['company_id' => $this->company->id, 'call_name' => $name, 'http_status' => 418, 'created_at' => '2026-12-27 02:00:00'])
        ->and($row->duration_ms)->toBeInt()->toBeGreaterThanOrEqual(0)->toBeLessThan(5_000);
    foreach (PRIVATE_VALUES as $value) {
        expect(json_encode($row))->not->toContain($value);
    }
})->with(['login', 'check_tin', 'submit', 'search', 'submission_status', 'document_details', 'cancel']);

test('the log has no room for an address, a body or a secret', function () {
    expect(Schema::getColumnListing('myinvois_api_logs'))
        ->toEqualCanonicalizing(['id', 'company_id', 'call_name', 'http_status', 'duration_ms', 'created_at']);
});

test('a call without an answer has no status', function () {
    Http::fake(fn () => Http::failedConnection());

    ($this->run)($this->calls['submit']);

    expect(DB::table('myinvois_api_logs')->sole()->http_status)->toBeNull();
});

test('each of two calls gets a row', function () {
    Http::fake([
        '*/documentsubmissions/*' => Http::response(['documentSummary' => [['uuid' => 'DOCUMENT1', 'status' => 'Invalid']]]),
        '*/details' => Http::response(['uuid' => 'DOCUMENT1', 'status' => 'Invalid']),
    ]);

    ($this->run)($this->calls['submission_status']);

    expect(DB::table('myinvois_api_logs')->orderBy('id')->pluck('call_name')->all())->toBe(['submission_status', 'document_details']);
});

test('trouble with the log never stops a call', function () {
    Exceptions::fake();
    Http::fake([
        '*/connect/token' => Http::response(['error' => 'invalid_client'], 400),
        '*/taxpayer/*' => Http::response(status: 200),
        '*/documentsubmissions/' => Http::failedConnection(),
    ]);
    MyInvoisApiLog::creating(fn () => throw new RuntimeException('The log is broken'));

    expect(($this->run)($this->calls['check_tin']))->toBe(TinAnswer::Match)
        ->and(($this->run)($this->calls['submit'])->kind)->toBe(AnswerKind::Unknown)
        ->and(fn () => ($this->run)($this->calls['login']))->toThrow(LoginRefusedException::class);

    Exceptions::assertReportedCount(3);
    $this->assertDatabaseCount('myinvois_api_logs', 0);
});

test('rows are deleted after 30 days, for every company', function () {
    foreach ([$this->company, Company::factory()->create()] as $company) {
        foreach (['2026-11-27 01:59:59', '2026-11-27 02:00:00', '2026-12-27 01:00:00'] as $moment) {
            DB::table('myinvois_api_logs')->insert([
                'id' => (string) str()->ulid(), 'company_id' => $company->id, 'call_name' => 'login', 'http_status' => 200,
                'duration_ms' => 10, 'created_at' => $moment,
            ]);
        }
    }

    $this->artisan('myinvois:delete-old-logs')->assertSuccessful();

    expect(DB::table('myinvois_api_logs')->orderBy('created_at')->pluck('created_at')->all())
        ->toBe(['2026-11-27 02:00:00', '2026-11-27 02:00:00', '2026-12-27 01:00:00', '2026-12-27 01:00:00']);
    $scheduled = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'myinvois:delete-old-logs'));
    expect($scheduled?->expression)->toBe('0 * * * *');
});
