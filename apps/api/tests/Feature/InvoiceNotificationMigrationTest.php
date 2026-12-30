<?php

use App\Actions\SubmitToMyInvois;
use App\Enums\CompanyRole;
use App\Jobs\SubmitInvoice;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Not RefreshDatabase, because MySQL commits every change of a table at once.
uses(DatabaseTruncation::class);

afterAll(function () {
    RefreshDatabaseState::$migrated = false;
});

const NOTIFICATIONS = 'invoice_notifications';

beforeEach(function () {
    Queue::fake([SubmitInvoice::class]);
    Http::preventStrayRequests();
    $this->migration = require database_path('migrations/2026_12_30_000001_create_invoice_notifications_table.php');
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    $this->invoice = issuedIn($this->company);
    $this->issued = DB::table('audit_logs')->where('action', 'issued')->sole();
    User::query()->findOrFail($this->issued->user_id)->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->add = fn (array $values = []) => DB::table(NOTIFICATIONS)->insert([
        'id' => (string) Str::ulid(), 'company_id' => $this->company->id, 'sales_document_id' => $this->invoice->id, 'user_id' => $this->issued->user_id,
        'audit_log_id' => $this->issued->id, 'result' => 'rejected', 'created_at' => now(), ...$values,
    ]);
    $this->definition = fn (): string => ((array) DB::selectOne('SHOW CREATE TABLE '.NOTIFICATIONS))['Create Table'];
    $this->rows = fn (): array => collect(Schema::getTableListing(schemaQualified: false))
        ->reject(NOTIFICATIONS)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()->all()])->all();
});

test('the migration goes up, down and up again, and changes no existing row', function () {
    ($this->add)();
    $definition = ($this->definition)();
    $rows = ($this->rows)();

    $this->migration->down();
    expect(Schema::hasTable(NOTIFICATIONS))->toBeFalse()->and(($this->rows)())->toEqual($rows);

    $this->migration->up();
    expect(($this->definition)())->toBe($definition)
        ->and(($this->rows)())->toEqual($rows)
        ->and(DB::table(NOTIFICATIONS)->count())->toBe(0);
});

test('the database refuses a second email for the same attempt and result', function () {
    ($this->add)();
    ($this->add)(['result' => 'timed_out']);

    expect(fn () => ($this->add)())->toThrow(QueryException::class, 'Duplicate entry');
});

test('the database refuses an email about an invoice of another company', function () {
    expect(fn () => ($this->add)(['company_id' => Company::factory()->create()->id]))->toThrow(QueryException::class, 'foreign key');
});

test('while the table is missing, invoices are sent and saved as always', function () {
    Http::fake([
        '*/connect/token' => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]),
        '*/documentsubmissions/' => Http::response('', 400),
    ]);
    $this->migration->down();

    try {
        $delay = currentCompany()->runFor($this->company, fn () => app(SubmitToMyInvois::class)->handle($this->invoice->id, 1));

        expect($delay)->toBeNull()
            ->and(DB::table('sales_documents')->value('status'))->toBe('rejected')
            ->and(DB::table('myinvois_submissions')->sole())->toMatchObject(['status' => 'rejected', 'locked_until' => null]);
    } finally {
        $this->migration->up();
    }
});
