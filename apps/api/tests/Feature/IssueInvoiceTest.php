<?php

use App\Actions\ChangeStock;
use App\Actions\SubmitToMyInvois;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\StockReason;
use App\Jobs\SubmitInvoice;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\Models\User;
use App\MyInvois\InvoiceDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

// Not RefreshDatabase, which wraps each test in a transaction: here the commits and rollbacks must be real.
uses(DatabaseTruncation::class);

// The rows of the last test stay behind, so whatever runs next has to start from a fresh database.
afterAll(function () {
    RefreshDatabaseState::$migrated = false;
});

beforeEach(function () {
    // 02:00 on the 27th in Malaysia, while it is still the 26th in UTC.
    $this->travelTo('2026-12-26 18:00:00');
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->otherCompany = Company::factory()->create();
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->url = "/api/companies/{$this->company->id}/invoices";
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    // What the job does is tested in SubmitInvoiceTest.
    $this->mock(SubmitToMyInvois::class)->allows('handle')->andReturnNull();
    Http::preventStrayRequests();

    $this->customer = customerIn($this->company, CUSTOMER_DETAILS);
    $this->product = productIn($this->company, ['sku' => 'CBL-001', 'track_stock' => true]);
    currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)
        ->handle($this->product, StockReason::OpeningBalance, '10', note: null, user: null));
    $this->rate = taxRateIn($this->company, ['name' => 'Service tax 8%', 'percentage' => '8.00']);

    // The level of the transaction is 0 only when nothing is left open.
    $this->jobs = [];
    Event::listen(function (JobProcessing $event): void {
        $this->jobs[] = ['name' => $event->job->resolveName(), 'transactions' => DB::transactionLevel()];
    });

    $this->line = fn (array $changes = []): array => [
        'product_id' => $this->product->id, 'description' => 'Network cable', 'classification_code' => '022',
        'unit_code' => 'MTR', 'quantity' => '3', 'unit_price' => '19.9', 'discount' => '0',
        'tax_rate_id' => $this->rate->id, ...$changes,
    ];
    $this->input = fn (array $changes = []): array => [
        'customer_id' => $this->customer->id, 'due_date' => '2027-01-31', 'payment_terms' => null, 'notes' => null,
        'round_to_five_sen' => false, 'lines' => [($this->line)()], ...$changes,
    ];
    $this->draft = fn (array $changes = []): string => $this->postJson($this->url, ($this->input)($changes))
        ->assertCreated()->json('data.id');
    $this->issue = fn (string $id, int $version = 1, string $key = 'key-1'): TestResponse => $this
        ->postJson("{$this->url}/{$id}/issue", ['version' => $version], ['Idempotency-Key' => $key]);
    $this->stock = fn (): string => DB::table('stock_levels')->where('product_id', $this->product->id)->value('quantity');
    $this->stored = fn (string $id): SalesDocument => currentCompany()
        ->runFor($this->company, fn (): SalesDocument => SalesDocument::query()->findOrFail($id));

    $this->assertNothingIssued = function (string $id): void {
        $this->assertDatabaseHas('sales_documents', [
            'id' => $id, 'status' => 'draft', 'number' => null, 'version' => 1, 'issue_date' => null,
            'company_snapshot' => null, 'customer_snapshot' => null, 'issue_key' => null,
        ]);
        $this->assertDatabaseCount('document_sequences', 0);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('audit_logs', 0);
        expect(($this->stock)())->toBe('10.0000')->and($this->jobs)->toBe([]);
    };
});

test('T-1: issuing a complete draft does everything at once', function () {
    $id = ($this->draft)();

    $response = ($this->issue)($id)->assertOk();

    $response->assertJson(['data' => [
        'id' => $id, 'number' => 'INV-000001', 'status' => 'queued', 'version' => 2, 'issue_date' => '2026-12-27',
        'customer_name' => 'Kedai Maju', 'total_payable' => '64.48',
    ]]);
    $stored = ($this->stored)($id);
    expect($stored->company_snapshot)->toEqual(COMPANY_DETAILS)
        ->and($stored->customer_snapshot)->toEqual(CUSTOMER_DETAILS)
        ->and(($this->stock)())->toBe('7.0000')
        ->and($this->jobs)->toBe([['name' => SubmitInvoice::class, 'transactions' => 0]]);
    $this->assertDatabaseHas('stock_movements', [
        'product_id' => $this->product->id, 'reason' => 'sale', 'quantity' => '-3.0000', 'level_after' => '7.0000',
        'note' => 'INV-000001', 'user_id' => $this->user->id,
    ]);
    $this->assertDatabaseHas('document_sequences', [
        'company_id' => $this->company->id, 'document_type' => 'invoice', 'next_number' => 2,
    ]);
    $this->assertDatabaseCount('audit_logs', 1);
    $log = currentCompany()->runFor($this->company, fn (): AuditLog => AuditLog::query()->firstOrFail());
    expect($log->only(['user_id', 'action', 'subject_type', 'subject_id', 'details']))->toBe([
        'user_id' => $this->user->id, 'action' => 'issued', 'subject_type' => 'invoice', 'subject_id' => $id,
        'details' => ['number' => 'INV-000001'],
    ]);
});

test('the ID number of the customer is not readable in the database, and not in the answer', function () {
    $response = ($this->issue)(($this->draft)())->assertOk();

    expect(json_encode(DB::table('sales_documents')->first()))->not->toContain(CUSTOMER_DETAILS['id_value'])
        ->and($response->content())->not->toContain(CUSTOMER_DETAILS['id_value'])
        ->and(array_intersect(['company_snapshot', 'customer_snapshot', 'issue_key'], array_keys($response->json('data'))))->toBe([]);
});

test('the ID number of a seller who is a person is not in the answer', function () {
    $this->company->update(['registration_type' => 'NRIC', 'registration_number' => '900101015555']);

    $response = ($this->issue)(($this->draft)())->assertOk();

    expect($response->content())->not->toContain('900101015555');
});

test('an issued invoice shows the seller and the buyer as they were then, and a draft has neither', function () {
    $id = ($this->draft)();
    $draft = $this->getJson("{$this->url}/{$id}")->assertOk()->json('data');
    expect($draft)->not->toHaveKey('seller')->not->toHaveKey('buyer');

    ($this->issue)($id)->assertOk();
    currentCompany()->runFor($this->company, function (): void {
        $this->company->update(['name' => 'New name', 'city' => 'New city']);
        $this->customer->update(['name' => 'New customer', 'phone' => '+60111111111']);
    });

    $issued = $this->getJson("{$this->url}/{$id}")->assertOk()->json('data');
    expect($issued['seller'])->toEqual(Arr::except(COMPANY_DETAILS, ['msic_code', 'registration_type']))
        ->and($issued['buyer'])->toEqual(Arr::except(CUSTOMER_DETAILS, ['id_type', 'id_value', 'is_general_public']));
});

test('numbers follow each other without a gap, and each company has its own', function () {
    DB::table('document_sequences')->insert([
        'id' => (string) str()->ulid(), 'company_id' => $this->otherCompany->id, 'document_type' => 'invoice', 'next_number' => 40,
    ]);

    $numbers = array_map(
        fn (int $turn): string => ($this->issue)(($this->draft)(), key: "key-{$turn}")->assertOk()->json('data.number'),
        [1, 2, 3],
    );

    expect($numbers)->toBe(['INV-000001', 'INV-000002', 'INV-000003']);
    $this->assertDatabaseHas('document_sequences', ['company_id' => $this->otherCompany->id, 'next_number' => 40]);
});

test('the numbers start with the prefix of this installation', function () {
    config(['invoicing.number_prefix' => 'SB2']);

    ($this->issue)(($this->draft)())->assertOk()->assertJsonPath('data.number', 'SB2-000001');
});

test('nothing is issued with a prefix that cannot be part of a number', function (mixed $prefix) {
    config(['invoicing.number_prefix' => $prefix]);
    $id = ($this->draft)();

    ($this->issue)($id)->assertServerError();

    ($this->assertNothingIssued)($id);
})->with(['empty' => '', 'missing' => null, 'with a space' => 'SB 2', 'with a line break' => "SB2\n", 'too long' => str_repeat('A', 21)]);

// Adding a row that exists locks it for reading, and then invoices issued at the same moment block each other.
test('the row that counts the numbers is only added for the first invoice', function () {
    $inserts = 0;
    DB::listen(function (QueryExecuted $query) use (&$inserts): void {
        $inserts += (int) str_starts_with($query->sql, 'insert ignore into `document_sequences`');
    });

    ($this->issue)(($this->draft)())->assertOk();
    ($this->issue)(($this->draft)(), key: 'key-2')->assertOk()->assertJsonPath('data.number', 'INV-000002');

    expect($inserts)->toBe(1);
});

test('T-2: everything that is missing is returned together, and nothing changes', function () {
    $this->company->forceFill(array_fill_keys(array_keys(array_diff_key(COMPANY_DETAILS, ['name' => 0, 'registration_type' => 0])), null))->save();
    $customer = customerIn($this->company);
    $id = ($this->draft)([
        'customer_id' => $customer->id,
        'due_date' => '2026-12-26',
        'lines' => [
            ($this->line)(),
            ($this->line)(['product_id' => null, 'description' => null, 'classification_code' => null, 'tax_rate_id' => null]),
        ],
    ]);

    $response = ($this->issue)($id)->assertUnprocessable();

    expect($response->json('errors'))->toBe([
        'company.tin' => ['Add the TIN of your company.'],
        'company.registration_number' => ['Add the registration number of your company.'],
        'company.msic_code' => ['Add the MSIC code of your company.'],
        'company.address_line_1' => ['Add address line 1 of your company.'],
        'company.city' => ['Add the city of your company.'],
        'company.state' => ['Add the state of your company.'],
        'company.country_code' => ['Add the country code of your company.'],
        'company.phone' => ['Add the phone of your company.'],
        'customer.tin' => ['Add the TIN of the customer.'],
        'customer.id_type' => ['Add the ID type of the customer.'],
        'customer.id_value' => ['Add the ID value of the customer.'],
        'customer.address_line_1' => ['Add address line 1 of the customer.'],
        'customer.city' => ['Add the city of the customer.'],
        'customer.state' => ['Add the state of the customer.'],
        'customer.country_code' => ['Add the country code of the customer.'],
        'customer.phone' => ['Add the phone of the customer.'],
        'due_date' => ['The due date is before the issue date, which is today.'],
        'lines.1.description' => ['Line 2: add a description.'],
        'lines.1.classification_code' => ['Line 2: choose a classification.'],
        'lines.1.tax_rate_id' => ['Line 2: choose a tax rate.'],
    ]);
    ($this->assertNothingIssued)($id);
});

test('an empty draft needs a customer and a line', function () {
    $id = ($this->draft)(['customer_id' => null, 'due_date' => null, 'lines' => []]);

    expect(($this->issue)($id)->assertUnprocessable()->json('errors'))->toBe([
        'customer_id' => ['Choose a customer.'],
        'lines' => ['Add at least one line.'],
    ]);
});

test('an exempt line needs its reason', function () {
    $exempt = taxRateIn($this->company, [
        'tax_type_code' => 'E', 'percentage' => '0', 'is_exempt' => true, 'exemption_reason' => 'Goods for export',
    ]);
    $id = ($this->draft)(['lines' => [($this->line)(['tax_rate_id' => $exempt->id])]]);
    DB::table('sales_document_lines')->update(['tax_exemption_reason' => null]);

    ($this->issue)($id)->assertUnprocessable()->assertOnlyJsonValidationErrors('lines.0.tax_rate_id');
});

test('a draft saved before unit codes were checked needs one that LHDN knows', function () {
    $id = ($this->draft)();
    DB::table('sales_document_lines')->update(['unit_code' => 'PCE']);

    ($this->issue)($id)->assertUnprocessable()
        ->assertJsonPath('errors', ['lines.0.unit_code' => ["Line 1: choose a unit code from LHDN's list, for example KGM."]]);

    ($this->assertNothingIssued)($id);
});

test('refuses details that LHDN would reject, because an issued invoice cannot be corrected', function (string $party, array $details, string $field, string $message) {
    currentCompany()->runFor($this->company, fn () => ($party === 'company' ? $this->company : $this->customer)->update($details));
    $id = ($this->draft)();

    ($this->issue)($id)->assertUnprocessable()->assertJsonPath('errors', ["{$party}.{$field}" => [$message]]);

    ($this->assertNothingIssued)($id);
})->with([
    'unknown MSIC code' => ['company', ['msic_code' => '99998'], 'msic_code', "The MSIC code of your company is not on LHDN's list."],
    'unknown state' => ['company', ['state' => 'Klang Valley'], 'state', 'The state of your company is not a state of Malaysia.'],
    'short phone' => ['company', ['phone' => '999'], 'phone', 'The phone of your company needs 8 to 20 digits.'],
    'state of a customer' => ['customer', ['state' => 'Atlantis'], 'state', 'The state of the customer is not a state of Malaysia.'],
    'code of a Malaysian state in another country' => [
        'customer', ['state' => '10', 'country_code' => 'SGP'], 'state', 'The state of the customer is the code of a Malaysian state, but the country is not MYS.',
    ],
    'phone of a customer' => ['customer', ['phone' => '(---)'], 'phone', 'The phone of the customer needs 8 to 20 digits.'],
]);

test('a state may be a name instead of a code', function () {
    $this->company->update(['state' => 'Kuala Lumpur']);

    ($this->issue)(($this->draft)())->assertOk();
});

test('a line does not need a unit code', function () {
    ($this->issue)(($this->draft)(['lines' => [($this->line)(['unit_code' => null])]]))->assertOk();
});

test('a TIN that LHDN does not accept stops the invoice', function () {
    $id = ($this->draft)();
    currentCompany()->runFor($this->company, fn () => $this->customer->forceFill(['tin_status' => 'invalid'])->save());

    ($this->issue)($id)->assertUnprocessable()->assertExactJson([
        'message' => 'The TIN and the ID of the customer do not match the records of LHDN. Correct them and check the TIN again.',
        'errors' => ['customer.tin' => ['The TIN and the ID of the customer do not match the records of LHDN. Correct them and check the TIN again.']],
    ]);

    ($this->assertNothingIssued)($id);
});

test('any other TIN can be issued, with a warning when it helps', function (array $details, ?string $warning) {
    $code = ($details['is_general_public'] ?? false) ? '004' : '022';
    $id = ($this->draft)(['lines' => [($this->line)(['classification_code' => $code])]]);
    currentCompany()->runFor($this->company, fn () => $this->customer->fill($details)->save()
        && $this->customer->forceFill(['tin_status' => $details['tin_status'] ?? 'not_checked'])->save());

    $shown = $this->getJson("{$this->url}/{$id}")->assertOk()->json('data.customer_tin_warning');

    $warning === null ? expect($shown)->toBeNull() : expect($shown)->toContain($warning);
    ($this->issue)($id)->assertOk()->assertJsonMissingPath('data.customer_tin_warning');
})->with([
    'not checked' => [[], 'was not checked with LHDN'],
    'valid' => [['tin_status' => 'valid'], null],
    'general public' => [['is_general_public' => true], null],
    'general public, once refused' => [['is_general_public' => true, 'tin_status' => 'invalid'], null],
    'General TIN for its buyer' => [['tin' => 'EI00000000040', 'id_value' => 'NA'], null],
    'General TIN for another buyer' => [['tin' => 'EI00000000040'], 'only for the government'],
]);

test('a customer of the general public needs only a name', function () {
    $public = customerIn($this->company, ['is_general_public' => true]);
    $lines = [($this->line)(['classification_code' => '004'])];

    ($this->issue)(($this->draft)(['customer_id' => $public->id, 'lines' => $lines]))->assertOk();
});

test('every line for the general public needs the classification that LHDN accepts for it', function () {
    $public = customerIn($this->company, ['is_general_public' => true]);
    $id = ($this->draft)(['customer_id' => $public->id, 'lines' => [
        ($this->line)(['classification_code' => '004']),
        ($this->line)(['classification_code' => '022']),
        ($this->line)(['classification_code' => null]),
    ]]);

    ($this->issue)($id)->assertUnprocessable()->assertJsonPath('errors', [
        'lines.1.classification_code' => ['Line 2: choose classification 004 (Consolidated e-Invoice), because the customer is the general public.'],
        'lines.2.classification_code' => ['Line 3: choose classification 004 (Consolidated e-Invoice), because the customer is the general public.'],
    ]);

    ($this->assertNothingIssued)($id);
});

test('an invoice may be due on the day it is issued, or have no due date', function (?string $dueDate) {
    ($this->issue)(($this->draft)(['due_date' => $dueDate]))->assertOk();
})->with(['2026-12-27', null]);

test('T-3: an old version is not issued', function () {
    $id = ($this->draft)();
    $this->putJson("{$this->url}/{$id}", [...($this->input)(), 'version' => 1, 'notes' => 'Changed'])->assertOk();

    ($this->issue)($id, version: 1)->assertConflict()->assertJson(['reason' => 'stale_version']);

    $this->assertDatabaseHas('sales_documents', ['id' => $id, 'status' => 'draft', 'version' => 2]);
    $this->assertDatabaseCount('document_sequences', 0);
    expect(($this->stock)())->toBe('10.0000')->and($this->jobs)->toBe([]);
});

test('T-4: the same key issues an invoice only once', function () {
    $id = ($this->draft)();

    $first = ($this->issue)($id)->assertOk();
    $second = ($this->issue)($id)->assertOk();

    $second->assertExactJson($first->json());
    $this->assertDatabaseHas('document_sequences', ['company_id' => $this->company->id, 'next_number' => 2]);
    $this->assertDatabaseCount('audit_logs', 1);
    expect(($this->stock)())->toBe('7.0000')->and($this->jobs)->toHaveCount(1);
});

test('T-5: the same key with another version is refused, and the first invoice stays as it is', function (int $version) {
    $id = ($this->draft)();
    $issued = ($this->issue)($id)->assertOk()->json();
    $row = DB::table('sales_documents')->first();

    ($this->issue)($id, version: $version)->assertUnprocessable()->assertJsonPath('errors', [
        'idempotency_key' => ['This Idempotency-Key was already used for another version of this invoice.'],
    ]);

    expect(DB::table('sales_documents')->first())->toEqual($row)
        ->and(($this->stock)())->toBe('7.0000')->and($this->jobs)->toHaveCount(1);
    ($this->issue)($id)->assertOk()->assertExactJson($issued);
})->with(['a newer version' => 2, 'another version' => 9]);

test('T-5: the version is compared with the one that was issued, also after later changes', function () {
    $id = ($this->draft)();
    $this->putJson("{$this->url}/{$id}", [...($this->input)(), 'version' => 1])->assertOk();
    ($this->issue)($id, version: 2)->assertOk();
    $this->assertDatabaseHas('sales_documents', ['id' => $id, 'issue_version' => 2, 'version' => 3, 'queued_at' => '2026-12-26 18:00:00']);

    ($this->issue)($id, version: 1)->assertUnprocessable()->assertOnlyJsonValidationErrors('idempotency_key');
    ($this->issue)($id, version: 2)->assertOk()->assertJsonPath('data.number', 'INV-000001');
});

test('a company that is not connected to MyInvois cannot issue', function () {
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::query()->delete());
    $id = ($this->draft)(['customer_id' => null]);

    ($this->issue)($id)->assertUnprocessable()->assertJsonPath('errors', [
        'connection' => ['Connect your company to MyInvois first.'],
        'customer_id' => ['Choose a customer.'],
    ]);

    ($this->assertNothingIssued)($id);
});

test('the connection of another company does not count', function () {
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::query()->delete());
    currentCompany()->runFor($this->otherCompany, fn () => MyInvoisConnection::factory()->create());

    ($this->issue)(($this->draft)())->assertUnprocessable()->assertOnlyJsonValidationErrors('connection');
});

test('an issued invoice can be fetched with its key after the connection is gone', function () {
    $id = ($this->draft)();
    ($this->issue)($id)->assertOk();
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::query()->delete());

    ($this->issue)($id)->assertOk()->assertJsonPath('data.number', 'INV-000001');
});

test('the invoice is issued even when the queue cannot be reached', function () {
    $id = ($this->draft)();
    Exceptions::fake();
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('Connection refused'));

    ($this->issue)($id)->assertOk()->assertJsonPath('data.number', 'INV-000001')->assertJsonPath('data.status', 'queued');

    Exceptions::assertReported(RuntimeException::class);
    $this->assertDatabaseHas('sales_documents', ['id' => $id, 'status' => 'queued']);
    expect(($this->stock)())->toBe('7.0000');
});

test('T-23: a document of exactly 300,000 bytes is issued, and one byte more is refused', function () {
    // An exempt line repeats its reason, so 100 long lines are more than LHDN accepts.
    $exempt = taxRateIn($this->company, [
        'tax_type_code' => 'E', 'percentage' => '0', 'is_exempt' => true, 'exemption_reason' => str_repeat('😀', 300),
    ]);
    $draftWith = fn (string $terms, int $extra = 0): string => ($this->draft)(['payment_terms' => $terms, 'lines' => array_map(
        fn (int $index): array => ($this->line)([
            'tax_rate_id' => $exempt->id, 'quantity' => '0.01',
            'description' => str_repeat('😀', 250 + ($index < intdiv($extra, 100) ? 25 : 0)),
        ]),
        range(0, 99),
    )]);
    $sizeOf = fn (string $id): int => strlen(currentCompany()
        ->runFor($this->company, fn (): string => app(InvoiceDocument::class)->toJson(($this->stored)($id), now())));
    $probe = $draftWith('a');
    ($this->issue)($probe, key: 'probe')->assertOk();
    $missing = 300_000 - $sizeOf($probe);
    $terms = $missing % 100 + 1;
    expect($missing)->toBeGreaterThan(0)->toBeLessThan(10_000);

    $tooLarge = $draftWith(str_repeat('a', $terms + 1), $missing);
    $stock = ($this->stock)();
    ($this->issue)($tooLarge, key: 'too-large')->assertUnprocessable()->assertJsonPath('errors', [
        'lines' => ['This invoice is larger than the 300 KB that LHDN accepts. Shorten its texts, or split it into several invoices.'],
    ]);
    $this->assertDatabaseHas('sales_documents', ['id' => $tooLarge, 'status' => 'draft', 'number' => null, 'issue_key' => null]);
    $this->assertDatabaseHas('document_sequences', ['company_id' => $this->company->id, 'next_number' => 2]);
    expect(($this->stock)())->toBe($stock)->and($this->jobs)->toHaveCount(1);

    $largest = $draftWith(str_repeat('a', $terms), $missing);
    ($this->issue)($largest, key: 'largest')->assertOk()->assertJsonPath('data.number', 'INV-000002');
    expect($sizeOf($largest))->toBe(300_000);
});

test('another key does not issue an invoice again', function () {
    $id = ($this->draft)();
    ($this->issue)($id)->assertOk();

    ($this->issue)($id, version: 2, key: 'key-2')->assertConflict()->assertJson(['reason' => 'not_draft']);

    expect(($this->stock)())->toBe('7.0000')->and($this->jobs)->toHaveCount(1);
});

test('a key belongs to one invoice of one company', function () {
    ($this->issue)(($this->draft)())->assertOk();
    $second = ($this->draft)();

    ($this->issue)($second)->assertUnprocessable()->assertOnlyJsonValidationErrors('idempotency_key');
    $this->assertDatabaseHas('sales_documents', ['id' => $second, 'status' => 'draft', 'number' => null]);

    draftIn($this->otherCompany, ['issue_key' => 'key-2']);
    ($this->issue)($second, key: 'key-2')->assertOk();
});

test('a refused attempt does not use up its key', function () {
    $id = ($this->draft)(['lines' => []]);
    ($this->issue)($id)->assertUnprocessable();
    $this->putJson("{$this->url}/{$id}", [...($this->input)(), 'version' => 1])->assertOk();

    ($this->issue)($id, version: 2)->assertOk()->assertJsonPath('data.number', 'INV-000001');
});

test('the key and the version are required, and nothing else is accepted', function (array $headers, array $body, string $field) {
    $id = ($this->draft)();

    $this->postJson("{$this->url}/{$id}/issue", $body, $headers)
        ->assertUnprocessable()->assertOnlyJsonValidationErrors($field);

    ($this->assertNothingIssued)($id);
})->with([
    'no key' => [[], ['version' => 1], 'idempotency_key'],
    'key in the body' => [[], ['version' => 1, 'idempotency_key' => 'a'], 'idempotency_key'],
    'empty key' => [['Idempotency-Key' => ''], ['version' => 1], 'idempotency_key'],
    'long key' => [['Idempotency-Key' => str_repeat('a', 101)], ['version' => 1], 'idempotency_key'],
    'no version' => [['Idempotency-Key' => 'a'], [], 'version'],
    'unknown field' => [['Idempotency-Key' => 'a'], ['version' => 1, 'number' => 'INV-000099'], 'number'],
]);

test('an issued invoice cannot be changed or deleted', function () {
    $id = ($this->draft)();
    $issued = ($this->issue)($id)->assertOk()->json();

    $this->putJson("{$this->url}/{$id}", [...($this->input)(), 'version' => 2, 'notes' => 'Changed'])
        ->assertConflict()->assertJson(['reason' => 'not_draft']);
    $this->deleteJson("{$this->url}/{$id}", ['version' => 2])->assertConflict()->assertJson(['reason' => 'not_draft']);

    $this->getJson("{$this->url}/{$id}")->assertOk()->assertExactJson($issued);
});

test('later changes of the company, customer and tax rate do not reach an issued invoice', function () {
    $id = ($this->draft)();
    $issued = ($this->issue)($id)->assertOk()->json();
    currentCompany()->runFor($this->company, function (): void {
        $this->company->update(['name' => 'New name', 'tin' => 'C1']);
        $this->customer->update(['name' => 'New customer', 'id_value' => '1']);
        $this->rate->update(['name' => 'Other', 'percentage' => '10.00']);
    });

    $this->getJson("{$this->url}/{$id}")->assertExactJson($issued);
    $this->getJson($this->url)->assertJsonPath('data.0.customer_name', 'Kedai Maju');
    $stored = ($this->stored)($id);
    expect($stored->company_snapshot)->toEqual(COMPANY_DETAILS)
        ->and($stored->customer_snapshot)->toEqual(CUSTOMER_DETAILS);
});

test('the models refuse to change an issued invoice', function (Closure $write) {
    $id = ($this->draft)();
    ($this->issue)($id)->assertOk();
    $rows = fn (): array => [DB::table('sales_documents')->get()->all(), DB::table('sales_document_lines')->get()->all()];
    $before = $rows();

    currentCompany()->runFor($this->company, fn () => expect(
        fn () => $write(SalesDocument::query()->with('lines')->findOrFail($id)),
    )->toThrow(LogicException::class));

    expect($rows())->toEqual($before);
})->with([
    'notes' => [fn (SalesDocument $invoice) => $invoice->update(['notes' => 'Changed'])],
    'number' => [fn (SalesDocument $invoice) => $invoice->forceFill(['number' => 'INV-000009'])->save()],
    'company details' => [fn (SalesDocument $invoice) => $invoice->forceFill(['company_snapshot' => ['name' => 'X']])->save()],
    'customer details' => [fn (SalesDocument $invoice) => $invoice->forceFill(['customer_snapshot' => ['name' => 'X']])->save()],
    'back to draft' => [fn (SalesDocument $invoice) => $invoice->forceFill(['status' => 'draft', 'number' => null])->save()],
    'delete' => [fn (SalesDocument $invoice) => $invoice->delete()],
    'a line' => [fn (SalesDocument $invoice) => $invoice->lines->firstOrFail()->forceFill(['description' => 'X'])->save()],
    'delete a line' => [fn (SalesDocument $invoice) => $invoice->lines->firstOrFail()->delete()],
    'add a line' => [fn (SalesDocument $invoice) => $invoice->lines->firstOrFail()->replicate()->forceFill(['position' => 2])->save()],
]);

test('a failure in the middle leaves the draft, the number, the stock and the log untouched', function (Closure $failOn) {
    $id = ($this->draft)();
    Exceptions::fake();
    $isBroken = true;
    $seen = null;
    $failOn(function () use (&$isBroken, &$seen): void {
        if ($isBroken) {
            // Proves that the work was really there before it was rolled back.
            $seen = [DB::table('document_sequences')->value('next_number'), ($this->stock)()];
            throw new RuntimeException('Forced failure');
        }
    });

    ($this->issue)($id)->assertInternalServerError();

    Exceptions::assertReported(RuntimeException::class);
    expect($seen)->toBe([2, '7.0000'])->and(DB::transactionLevel())->toBe(0);
    ($this->assertNothingIssued)($id);

    $isBroken = false;
    $this->putJson("{$this->url}/{$id}", [...($this->input)(), 'version' => 1, 'notes' => 'Still a draft'])->assertOk();
    ($this->issue)($id, version: 2)->assertOk()->assertJsonPath('data.number', 'INV-000001');
    expect(($this->stock)())->toBe('7.0000')->and($this->jobs)->toHaveCount(1);
})->with([
    'before the audit row' => [fn (Closure $fail) => AuditLog::creating($fail)],
    'after the audit row' => [fn (Closure $fail) => AuditLog::created($fail)],
]);

test('stock is taken once for each product, and only from products that track it', function () {
    $untracked = productIn($this->company);
    $id = ($this->draft)(['lines' => [
        ($this->line)(['quantity' => '1.5']),
        ($this->line)(['product_id' => $untracked->id]),
        ($this->line)(['product_id' => null]),
        ($this->line)(['quantity' => '2.25']),
    ]]);

    ($this->issue)($id)->assertOk();

    expect(($this->stock)())->toBe('6.2500');
    $this->assertDatabaseCount('stock_movements', 2);
});

test('every product without enough stock is returned together, and nothing changes', function () {
    $second = productIn($this->company, ['track_stock' => true]);
    $id = ($this->draft)(['lines' => [
        ($this->line)(['quantity' => '6']),
        ($this->line)(['product_id' => $second->id, 'quantity' => '1']),
        ($this->line)(['quantity' => '6']),
    ]]);

    expect(($this->issue)($id)->assertUnprocessable()->json('errors'))->toEqual([
        'lines.0.quantity' => ['Line 1: There is not enough stock. The current level is 10.'],
        'lines.1.quantity' => ['Line 2: There is not enough stock. The current level is 0.'],
    ]);
    ($this->assertNothingIssued)($id);
});

test('stock may go below zero when the company allows it', function () {
    $this->company->update(['allow_negative_stock' => true]);

    ($this->issue)(($this->draft)(['lines' => [($this->line)(['quantity' => '12'])]]))->assertOk();

    expect(($this->stock)())->toBe('-2.0000');
});

test('amounts that no longer match the lines are not issued', function (string $table, string $column) {
    $id = ($this->draft)();
    DB::table($table)->update([$column => '1.00']);
    Exceptions::fake();

    ($this->issue)($id)->assertInternalServerError();

    Exceptions::assertReported(LogicException::class);
    ($this->assertNothingIssued)($id);
})->with([['sales_documents', 'total_payable'], ['sales_document_lines', 'tax']]);

test('T-24: an invoice of another company cannot be issued', function () {
    $foreign = draftIn($this->otherCompany);

    ($this->issue)($foreign->id)->assertNotFound();

    $this->assertDatabaseHas('sales_documents', ['id' => $foreign->id, 'status' => 'draft']);
});

test('a copy of an issued invoice is a clean draft', function () {
    $id = ($this->draft)();
    ($this->issue)($id)->assertOk();

    $copy = $this->postJson("{$this->url}/{$id}/duplicate")->assertCreated()->json('data.id');

    $this->assertDatabaseHas('sales_documents', [
        'id' => $copy, 'status' => 'draft', 'number' => null, 'company_snapshot' => null, 'customer_snapshot' => null, 'issue_key' => null,
    ]);
    ($this->issue)($copy, key: 'key-2')->assertOk()->assertJsonPath('data.number', 'INV-000002');
});
