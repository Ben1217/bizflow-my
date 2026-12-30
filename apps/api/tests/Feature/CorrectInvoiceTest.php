<?php

use App\Actions\ChangeStock;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\StockReason;
use App\Jobs\SubmitInvoice;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\MyInvoisSubmission;
use App\Models\Product;
use App\Models\SalesDocument;
use App\Models\SalesDocumentCorrection;
use App\Models\User;
use App\MyInvois\WaitingInvoices;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

// Not RefreshDatabase, which wraps each test in a transaction: here the commits and rollbacks must be real.
uses(DatabaseTruncation::class);

// The rows of the last test stay behind, so whatever runs next has to start from a fresh database.
afterAll(function () {
    RefreshDatabaseState::$migrated = false;
});

// What a refused correction must leave as it was.
const CORRECTED_TABLES = [
    'sales_documents', 'sales_document_lines', 'sales_document_corrections', 'stock_levels', 'stock_movements',
    'myinvois_submissions', 'audit_logs', 'payments', 'document_sequences',
];

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL, 'name' => 'Aminah']);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    Queue::fake();

    $this->stocked = function (string $quantity = '10', array $attributes = []): Product {
        $product = productIn($this->company, ['track_stock' => true, ...$attributes]);
        currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)
            ->handle($product, StockReason::OpeningBalance, $quantity, note: null, user: null));

        return $product;
    };
    $this->product = ($this->stocked)();
    $this->rate = taxRateIn($this->company, ['name' => 'Service tax 8%', 'percentage' => '8.00']);
    $this->draftLine = fn (array $changes = []): array => [
        'product_id' => $this->product->id, 'description' => 'Network cable', 'classification_code' => '022', 'unit_code' => 'MTR',
        'quantity' => '4', 'unit_price' => '10', 'discount' => '0', 'tax_rate_id' => $this->rate->id, ...$changes,
    ];
    $this->newLine = fn (array $changes = []): array => ($this->draftLine)(['saved_line' => null, 'keeps_saved_tax' => false, ...$changes]);
    $this->makeInvoice = function (array $changes = []): SalesDocument {
        $this->invoice = invalidIn($this->company, ['lines' => [
            ($this->draftLine)(), ($this->draftLine)(['product_id' => null, 'description' => 'Installation', 'quantity' => '1', 'unit_price' => '50']),
        ], ...$changes]);
        $this->url = "/api/companies/{$this->company->id}/invoices/{$this->invoice->id}";
        Queue::fake();

        return $this->invoice;
    };
    ($this->makeInvoice)();

    $this->correct = fn (array $input, string $key = 'key-1'): TestResponse => $this
        ->postJson("{$this->url}/correction", $input, ['Idempotency-Key' => $key]);
    $this->stock = fn (?Product $product = null): string => DB::table('stock_levels')->where('product_id', ($product ?? $this->product)->id)->value('quantity');
    $this->setInvoice = fn (array $values) => DB::table('sales_documents')->where('id', $this->invoice->id)->update($values);
    $this->rows = fn (): array => collect(CORRECTED_TABLES)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()->all()])->all();
    $this->assertNothingChanged = function (Closure $try): void {
        $before = ($this->rows)();
        Queue::fake();
        $try();
        expect(($this->rows)())->toEqual($before);
        Queue::assertNothingPushed();
        // And the lock did not stay open.
        expect(fn () => currentCompany()->runFor($this->company, fn () => $this->invoice->fresh()->forceFill(['notes' => 'Changed'])->save()))
            ->toThrow(LogicException::class);
    };
    // As if LHDN found the corrected invoice invalid too.
    $this->refuseAgain = function (): void {
        ($this->setInvoice)(['status' => 'invalid']);
        DB::table('myinvois_submissions')->where('status', 'pending')->update(['status' => 'rejected']);
    };
});

test('T-11: a refused invoice is corrected under the same number, and its history is kept', function (string $status) {
    if ($status === 'rejected') {
        DB::table('myinvois_submissions')->update(['status' => 'rejected', 'document_uuid' => null]);
        ($this->setInvoice)(['status' => 'rejected']);
    }
    $before = DB::table('sales_documents')->sole();
    $attempt = DB::table('myinvois_submissions')->sole();
    $this->travel(3)->days();

    $response = ($this->correct)(correctionOf($this->invoice, ['notes' => 'Corrected'], ['quantity' => '3']))->assertOk();

    $response->assertJson(['data' => [
        'number' => 'INV-000001', 'status' => 'queued', 'version' => 3, 'issue_date' => '2026-12-27', 'notes' => 'Corrected',
        'total_excluding_tax' => '80.00', 'total_tax' => '6.40', 'total_payable' => '86.40',
        'lhdn' => ['uuid' => null, 'errors' => [], 'attention' => null],
    ]]);
    $after = DB::table('sales_documents')->sole();
    foreach (['number', 'issue_date', 'issue_key', 'issue_version', 'company_id', 'created_by', 'created_at'] as $column) {
        expect($after->{$column})->toBe($before->{$column});
    }
    expect($after->queued_at)->toBe('2026-12-30 02:00:00')
        ->and(DB::table('myinvois_submissions')->where('id', $attempt->id)->sole())->toEqual($attempt)
        ->and(DB::table('myinvois_submissions')->where('id', '!=', $attempt->id)->sole())
        ->toMatchObject(['status' => 'pending', 'sent_at' => null, 'locked_until' => null, 'document_uuid' => null])
        ->and(($this->stock)())->toBe('7.0000');
    $this->assertDatabaseHas('audit_logs', ['action' => 'corrected', 'subject_id' => $this->invoice->id, 'user_id' => $this->user->id]);
    Queue::assertPushed(SubmitInvoice::class, 1);
    $corrected = collect($response->json('data.timeline'))->last();
    expect($corrected)->toBe(['type' => 'corrected', 'at' => '2026-12-30T02:00:00.000000Z', 'by' => 'Aminah']);
})->with(['invalid', 'rejected']);

test('T-11: the corrected invoice becomes valid at LHDN with the same number', function () {
    ($this->correct)(correctionOf($this->invoice, firstLine: ['quantity' => '3']))->assertOk();
    $sent = null;
    Http::fake([
        '*/connect/token' => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]),
        '*/documentsubmissions/SUBMISSION2*' => Http::response(['documentSummary' => [['uuid' => 'DOCUMENT2', 'status' => 'Valid', 'longId' => 'LONG2']]]),
        '*/documentsubmissions/' => function ($request) use (&$sent) {
            $sent = json_decode((string) base64_decode($request['documents'][0]['document']), true);

            return Http::response(['submissionUid' => 'SUBMISSION2', 'acceptedDocuments' => [['uuid' => 'DOCUMENT2', 'invoiceCodeNumber' => 'INV-000001']], 'rejectedDocuments' => []], 202);
        },
    ]);
    // The first document was accepted at this same moment.
    $this->travel(5)->seconds();
    $job = (new SubmitInvoice($this->company->id, $this->invoice->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $this->travel(5)->seconds();
    $this->postJson("{$this->url}/check")->assertOk()->assertJson(['data' => ['number' => 'INV-000001', 'status' => 'valid', 'lhdn' => ['uuid' => 'DOCUMENT2']]]);
    expect($sent['Invoice'][0]['ID'][0]['_'])->toBe('INV-000001')
        ->and($sent['Invoice'][0]['LegalMonetaryTotal'][0]['PayableAmount'][0]['_'])->toEqual(86.4)
        ->and(DB::table('myinvois_submissions')->orderBy('id')->pluck('status')->all())->toBe(['accepted', 'accepted']);
});

test('a correction in the same second as the refused document waits before it is sent', function () {
    DB::table('myinvois_submissions')->update(['issued_at' => now()]);
    ($this->correct)(correctionOf($this->invoice))->assertOk();

    // Any request would fail, because none is expected.
    $job = (new SubmitInvoice($this->company->id, $this->invoice->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    // Otherwise a search at LHDN by time could not tell the two documents apart.
    $job->assertReleased();
    expect(DB::table('myinvois_submissions')->where('status', 'pending')->sole()->sent_at)->toBeNull();
});

test('corrections and previews are limited per minute', function (string $path, int $limit) {
    $send = fn (): TestResponse => $this->postJson("{$this->url}/{$path}", [], ['Idempotency-Key' => 'key-1']);
    foreach (range(1, $limit) as $try) {
        $send()->assertUnprocessable();
    }

    $send()->assertTooManyRequests();
})->with([['correction', 10], ['correction/preview', 60]]);

test('the older version is saved whole and encrypted', function () {
    $before = $this->invoice;

    ($this->correct)(correctionOf($this->invoice, ['notes' => 'Other'], ['description' => 'Fibre cable', 'quantity' => '1']))->assertOk();

    $raw = json_encode(DB::table('sales_document_corrections')->get()->all());
    expect($raw)->not->toContain('Kedai Maju')->not->toContain('Network cable')->not->toContain(CUSTOMER_DETAILS['tin'])->not->toContain(CUSTOMER_DETAILS['id_value'])
        ->not->toContain(COMPANY_DETAILS['tin'])->not->toContain(COMPANY_DETAILS['registration_number']);
    $copy = currentCompany()->runFor($this->company, fn () => SalesDocumentCorrection::query()->sole());
    expect($copy->only(['version', 'correction_key', 'sales_document_id', 'user_id']))->toBe(
        ['version' => 2, 'correction_key' => 'key-1', 'sales_document_id' => $this->invoice->id, 'user_id' => $this->user->id],
    )->and($copy->content)->toMatchArray([
        'status' => 'invalid', 'customer_id' => $before->customer_id, 'issue_date' => '2026-12-27', 'due_date' => null, 'payment_terms' => null, 'notes' => null,
        'round_to_five_sen' => false, 'total_excluding_tax' => '90.00', 'total_tax' => '7.20', 'total_including_tax' => '97.20',
        'rounding' => '0.00', 'total_payable' => '97.20', 'company_snapshot' => $before->company_snapshot, 'customer_snapshot' => $before->customer_snapshot,
    ])->and($copy->content['lines'])->toHaveCount(2)
        ->and($copy->content['lines'][0])->toEqual([
            'position' => 1, 'product_id' => $this->product->id, 'description' => 'Network cable', 'classification_code' => '022', 'unit_code' => 'MTR',
            'quantity' => '4.0000', 'unit_price' => '10.0000', 'discount' => '0.00', 'tax_rate_id' => $this->rate->id, 'tax_name' => 'Service tax 8%',
            'tax_type_code' => '02', 'tax_percentage' => '8.00', 'tax_exemption_reason' => null, 'gross' => '40.00', 'taxable' => '40.00', 'tax' => '3.20', 'total' => '43.20',
        ]);
});

test('only an invoice that LHDN refused can be corrected', function (string $status) {
    ($this->setInvoice)(['status' => $status, 'cancelled_at' => $status === 'cancelled' ? now() : null]);
    $input = correctionOf($this->invoice, ['notes' => 'Corrected']);

    ($this->assertNothingChanged)(fn () => ($this->correct)($input)->assertConflict()->assertJsonPath('reason', 'not_refused'));
    ($this->assertNothingChanged)(fn () => $this->postJson("{$this->url}/correction/preview", $input)->assertConflict()->assertJsonPath('reason', 'not_refused'));
})->with(['queued', 'needs_reconciliation', 'submitted', 'valid', 'cancelled']);

test('a draft is not corrected', function () {
    $draft = draftIn($this->company);

    $this->postJson("/api/companies/{$this->company->id}/invoices/{$draft->id}/correction", [...correctionOf($this->invoice), 'version' => 1], ['Idempotency-Key' => 'key-1'])
        ->assertConflict()->assertJsonPath('reason', 'not_refused');
});

test('an old version is not corrected', function () {
    ($this->assertNothingChanged)(fn () => ($this->correct)(correctionOf($this->invoice, ['version' => 1]))->assertConflict()->assertJsonPath('reason', 'stale_version'));
});

test('an invoice that is still being sent or cancelled is not corrected', function (Closure $change, string $reason) {
    $change->call($this);

    ($this->assertNothingChanged)(fn () => ($this->correct)(correctionOf($this->invoice))->assertConflict()->assertJsonPath('reason', $reason));
})->with([
    'an open attempt' => [fn () => currentCompany()->runFor($this->company, fn () => (new MyInvoisSubmission)
        ->forceFill(['sales_document_id' => $this->invoice->id, 'status' => 'pending', 'issued_at' => now()])->save()), 'being_sent'],
    'a locked attempt' => [fn () => DB::table('myinvois_submissions')->update(['locked_until' => now()->addMinute()]), 'being_sent'],
    'a cancellation' => [fn () => ($this->setInvoice)(['cancel_requested_at' => now()]), 'being_cancelled'],
]);

test('the same key and version correct only once', function () {
    $input = correctionOf($this->invoice, firstLine: ['quantity' => '3']);
    $first = ($this->correct)($input)->assertOk();

    ($this->assertNothingChanged)(fn () => expect(($this->correct)($input)->assertOk()->json())->toBe($first->json()));
});

test('a key that was already used is refused', function (bool $isOtherInvoice) {
    ($this->correct)(correctionOf($this->invoice))->assertOk();
    $isOtherInvoice ? ($this->makeInvoice)() : ($this->refuseAgain)();

    ($this->assertNothingChanged)(fn () => ($this->correct)(correctionOf($this->invoice, ['version' => $isOtherInvoice ? 2 : 3]))->assertUnprocessable()->assertJsonValidationErrors('idempotency_key'));
})->with(['for another version' => false, 'for another invoice' => true]);

test('the key of another company does not count', function () {
    $other = Company::factory()->create(COMPANY_DETAILS);
    $invoice = invalidIn($other);
    currentCompany()->runFor($other, fn () => (new SalesDocumentCorrection)->forceFill([
        'sales_document_id' => $invoice->id, 'user_id' => $this->user->id, 'version' => 2, 'correction_key' => 'key-1', 'content' => [],
    ])->save());

    ($this->correct)(correctionOf($this->invoice))->assertOk();
});

test('T-24: an invoice of another company cannot be corrected or previewed', function () {
    $invoice = invalidIn(Company::factory()->create(COMPANY_DETAILS));
    $url = "/api/companies/{$this->company->id}/invoices/{$invoice->id}/correction";

    $this->postJson($url, correctionOf($invoice), ['Idempotency-Key' => 'key-1'])->assertNotFound();
    $this->postJson("{$url}/preview", correctionOf($invoice))->assertNotFound();
});

test('records of another company are not accepted', function (string $field, Closure $id) {
    $other = Company::factory()->create();
    $foreign = $id($other);
    $input = str_starts_with($field, 'lines') ? correctionOf($this->invoice, firstLine: [substr($field, 8) => $foreign, 'keeps_saved_tax' => false])
        : correctionOf($this->invoice, [$field => $foreign]);

    ($this->assertNothingChanged)(fn () => ($this->correct)($input)->assertUnprocessable()->assertJsonValidationErrors($field));
})->with([
    'customer' => ['customer_id', fn (Company $other) => customerIn($other)->id],
    'product' => ['lines.0.product_id', fn (Company $other) => productIn($other)->id],
    'tax rate' => ['lines.0.tax_rate_id', fn (Company $other) => taxRateIn($other)->id],
]);

test('the input is checked', function (array $changes, array $firstLine, string $field) {
    ($this->assertNothingChanged)(fn () => ($this->correct)(correctionOf($this->invoice, $changes, $firstLine))->assertUnprocessable()->assertJsonValidationErrors($field));
})->with([
    'no version' => [['version' => null], [], 'version'],
    'unknown choice for the customer' => [['customer_details' => 'both'], [], 'customer_details'],
    'unknown choice for the company' => [['company_details' => null], [], 'company_details'],
    'unknown field' => [['number' => 'INV-000009'], [], 'number'],
    'issue date' => [['issue_date' => '2020-01-01'], [], 'issue_date'],
    'saved tax and a rate' => [[], ['tax_rate_id' => 'anything'], 'lines.0.tax_rate_id'],
    'saved tax of no line' => [[], ['saved_line' => null], 'lines.0.keeps_saved_tax'],
    'a line that the invoice does not have' => [[], ['saved_line' => 3], 'lines.0.saved_line'],
    'one line twice' => [[], ['saved_line' => 2], 'lines.0.saved_line'],
    'discount above the line' => [[], ['discount' => '41'], 'lines.0.discount'],
    'no quantity' => [[], ['quantity' => '0'], 'lines.0.quantity'],
]);

test('a correction needs a key', function () {
    ($this->assertNothingChanged)(fn () => $this->postJson("{$this->url}/correction", correctionOf($this->invoice))->assertUnprocessable()->assertJsonValidationErrors('idempotency_key'));
});

test('a line keeps its saved tax while the user does not change it', function (Closure $changeRate) {
    $changeRate->call($this);

    ($this->correct)(correctionOf($this->invoice, firstLine: ['quantity' => '2']))->assertOk()->assertJson(['data' => ['total_tax' => '5.60', 'lines' => [
        ['quantity' => '2.0000', 'tax_name' => 'Service tax 8%', 'tax_type_code' => '02', 'tax_percentage' => '8.00', 'tax_exemption_reason' => null, 'tax' => '1.60'],
        ['quantity' => '1.0000', 'tax_name' => 'Service tax 8%', 'tax_type_code' => '02', 'tax_percentage' => '8.00', 'tax_exemption_reason' => null, 'tax' => '4.00'],
    ]]]);
})->with([
    'the rate is the same' => [fn () => null],
    'the rate was changed' => [fn () => $this->putJson("/api/companies/{$this->company->id}/tax-rates/{$this->rate->id}", [
        'name' => 'Sales tax', 'tax_type_code' => '01', 'percentage' => '10.00', 'is_exempt' => false, 'exemption_reason' => null,
    ])->assertOk()],
    // The app refuses this, see the next test. So the row is removed behind its back.
    'the rate was deleted' => [function () {
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        DB::table('tax_rates')->where('id', $this->rate->id)->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }],
]);

test('a tax rate on an issued invoice cannot be deleted in the app', function () {
    $this->deleteJson("/api/companies/{$this->company->id}/tax-rates/{$this->rate->id}")->assertConflict();

    $this->assertDatabaseHas('tax_rates', ['id' => $this->rate->id]);
});

test('a line keeps its saved reason for an exemption', function () {
    $exempt = taxRateIn($this->company, ['name' => 'Exempt', 'tax_type_code' => 'E', 'percentage' => '0.00', 'is_exempt' => true, 'exemption_reason' => 'Order 2018']);
    ($this->makeInvoice)(['lines' => [($this->draftLine)(['tax_rate_id' => $exempt->id])]]);
    DB::table('tax_rates')->where('id', $exempt->id)->update(['name' => 'Free', 'exemption_reason' => 'Order 2026']);

    ($this->correct)(correctionOf($this->invoice, firstLine: ['quantity' => '2']))->assertOk()
        ->assertJsonPath('data.lines.0.tax_name', 'Exempt')->assertJsonPath('data.lines.0.tax_exemption_reason', 'Order 2018');
});

test('a line keeps its own tax when it moves', function () {
    $other = taxRateIn($this->company, ['name' => 'Service tax 6%', 'percentage' => '6.00']);
    ($this->makeInvoice)(['lines' => [($this->draftLine)(), ($this->draftLine)(['description' => 'Installation', 'product_id' => null, 'tax_rate_id' => $other->id])]]);
    DB::table('tax_rates')->update(['percentage' => '10.00']);
    $input = correctionOf($this->invoice);

    ($this->correct)([...$input, 'lines' => array_reverse($input['lines'])])->assertOk()
        ->assertJsonPath('data.lines.0.description', 'Installation')->assertJsonPath('data.lines.0.tax_percentage', '6.00')
        ->assertJsonPath('data.lines.1.description', 'Network cable')->assertJsonPath('data.lines.1.tax_percentage', '8.00');
});

test("a new line, and a rate that the user picks, get today's tax", function () {
    DB::table('tax_rates')->where('id', $this->rate->id)->update(['name' => 'Service tax 10%', 'percentage' => '10.00']);
    $input = correctionOf($this->invoice, firstLine: ['keeps_saved_tax' => false, 'tax_rate_id' => $this->rate->id]);

    ($this->correct)([...$input, 'lines' => [...$input['lines'], ($this->newLine)(['product_id' => null])]])->assertOk()->assertJson(['data' => ['lines' => [
        ['tax_name' => 'Service tax 10%', 'tax_percentage' => '10.00', 'tax' => '4.00'],
        ['tax_name' => 'Service tax 8%', 'tax_percentage' => '8.00', 'tax' => '4.00'],
        ['tax_name' => 'Service tax 10%', 'tax_percentage' => '10.00', 'tax' => '4.00'],
    ]]]);
});

test('the details of the customer and the company are kept, or replaced by the current ones', function (string $customer, string $company, string $name, string $city) {
    DB::table('customers')->update(['name' => 'Kedai Baharu']);
    DB::table('companies')->where('id', $this->company->id)->update(['city' => 'Klang']);

    ($this->correct)(correctionOf($this->invoice, ['customer_details' => $customer, 'company_details' => $company]))->assertOk()
        ->assertJsonPath('data.buyer.name', $name)->assertJsonPath('data.seller.city', $city);
})->with([
    'both kept' => ['saved', 'saved', 'Kedai Maju', 'Kuala Lumpur'],
    'current customer' => ['current', 'saved', 'Kedai Baharu', 'Kuala Lumpur'],
    'current company' => ['saved', 'current', 'Kedai Maju', 'Klang'],
]);

test('another customer always brings the current details', function () {
    $other = customerIn($this->company, [...CUSTOMER_DETAILS, 'name' => 'Kedai Lain']);

    ($this->correct)(correctionOf($this->invoice, ['customer_id' => $other->id]))->assertOk()
        ->assertJsonPath('data.customer_id', $other->id)->assertJsonPath('data.buyer.name', 'Kedai Lain');
});

test('details that LHDN would refuse are refused, whether they are saved or current', function (string $party, string $choice) {
    if ($choice === 'saved') {
        $snapshot = [...($party === 'company' ? COMPANY_DETAILS : CUSTOMER_DETAILS), 'state' => 'Nowhere', 'city' => null];
        ($this->setInvoice)(["{$party}_snapshot" => encrypt(json_encode($snapshot), false)]);
    } else {
        DB::table($party === 'company' ? 'companies' : 'customers')->update(['state' => 'Nowhere', 'city' => null]);
    }

    ($this->assertNothingChanged)(fn () => ($this->correct)(correctionOf($this->invoice, ["{$party}_details" => $choice]))
        ->assertUnprocessable()->assertJsonValidationErrors(["{$party}.city", "{$party}.state"]));
})->with(['company', 'customer'])->with(['saved', 'current']);

test('a TIN that LHDN does not know stops the correction, also when it is the saved one', function (string $choice) {
    DB::table('customers')->update(['tin_status' => 'invalid']);

    ($this->assertNothingChanged)(fn () => ($this->correct)(correctionOf($this->invoice, ['customer_details' => $choice]))
        ->assertUnprocessable()->assertJsonValidationErrors('customer.tin'));
})->with(['saved', 'current']);

test('the other checks from issuing are repeated', function (array $changes, array $firstLine, string $field, string $message) {
    ($this->assertNothingChanged)(fn () => ($this->correct)(correctionOf($this->invoice, $changes, $firstLine))
        ->assertUnprocessable()->assertJsonValidationErrors([$field => $message]));
})->with([
    'customer' => [['customer_id' => null], [], 'customer_id', 'Choose a customer.'],
    'lines' => [['lines' => []], [], 'lines', 'Add at least one line.'],
    'description' => [[], ['description' => null], 'lines.0.description', 'add a description'],
    'tax rate' => [[], ['keeps_saved_tax' => false], 'lines.0.tax_rate_id', 'choose a tax rate'],
    'due date' => [['due_date' => '2026-12-26'], [], 'due_date', 'before the issue date'],
]);

test('the due date is compared with the original issue date', function () {
    $this->travel(10)->days();

    ($this->correct)(correctionOf($this->invoice, ['due_date' => '2026-12-27']))->assertOk()->assertJsonPath('data.due_date', '2026-12-27');
});

test('a company that is not connected to MyInvois cannot correct', function () {
    DB::table('myinvois_connections')->delete();

    ($this->assertNothingChanged)(fn () => ($this->correct)(correctionOf($this->invoice))->assertUnprocessable()->assertJsonValidationErrors('connection'));
});

test('T-23: a corrected invoice that is too large is refused', function () {
    // An exempt line repeats its reason, so 98 more long lines are too much.
    $exempt = taxRateIn($this->company, [
        'tax_type_code' => 'E', 'percentage' => '0', 'is_exempt' => true, 'exemption_reason' => str_repeat('😀', 300),
    ]);
    $line = ($this->newLine)(['product_id' => null, 'description' => str_repeat('😀', 300), 'tax_rate_id' => $exempt->id]);
    $input = correctionOf($this->invoice);
    $input['lines'] = [...$input['lines'], ...array_fill(0, 98, $line)];

    ($this->assertNothingChanged)(fn () => ($this->correct)($input)->assertUnprocessable()->assertJsonValidationErrors(['lines' => '300 KB']));
});

test('the total cannot go below what is already paid', function (string $paid, bool $isVoided, int $status) {
    paymentOf($this->invoice, ['amount' => $paid, ...($isVoided ? ['voided_at' => now(), 'voided_by' => $this->user->id] : [])]);
    // 50 with 8% tax.
    $input = correctionOf($this->invoice);
    $try = fn () => ($this->correct)([...$input, 'lines' => [$input['lines'][1]]])->assertStatus($status);

    $status === 200 ? $try()->assertJsonPath('data.total_payable', '54.00') : ($this->assertNothingChanged)(fn () => $try()->assertJsonValidationErrors(['lines' => 'RM 54.01']));
})->with([
    'more was paid' => ['54.01', false, 422],
    'exactly that was paid' => ['54.00', false, 200],
    'the payment was voided' => ['97.20', true, 200],
]);

test('the stock follows the corrected lines', function (Closure $change, string $stock, array $movements) {
    $input = correctionOf($this->invoice);
    $input['lines'] = $change->call($this, $input['lines']);
    $before = DB::table('stock_movements')->pluck('id');

    ($this->correct)($input)->assertOk();

    $new = DB::table('stock_movements')->whereNotIn('id', $before)->orderBy('id')->get();
    expect(($this->stock)())->toBe($stock)
        ->and($new->map(fn (stdClass $row): array => [$row->reason, $row->quantity])->all())->toBe($movements)
        ->and($new->pluck('note')->unique()->values()->all())->toBe($movements === [] ? [] : ['INV-000001']);
})->with([
    'less' => [fn (array $lines): array => [[...$lines[0], 'quantity' => '1'], $lines[1]], '9.0000', [['sale_cancelled', '4.0000'], ['sale', '-1.0000']]],
    // Only possible because the four come back first.
    'as much as there ever was' => [fn (array $lines): array => [[...$lines[0], 'quantity' => '10'], $lines[1]], '0.0000', [['sale_cancelled', '4.0000'], ['sale', '-10.0000']]],
    'removed' => [fn (array $lines): array => [$lines[1]], '10.0000', [['sale_cancelled', '4.0000']]],
    'on two lines' => [fn (array $lines): array => [...$lines, ($this->newLine)(['quantity' => '2'])], '4.0000', [['sale_cancelled', '4.0000'], ['sale', '-6.0000']]],
    'split without a difference' => [fn (array $lines): array => [[...$lines[0], 'quantity' => '3'], $lines[1], ($this->newLine)(['quantity' => '1'])], '6.0000', []],
    'only another text' => [fn (array $lines): array => [[...$lines[0], 'description' => 'Fibre cable'], $lines[1]], '6.0000', []],
]);

test('a product that is added is taken, and one that is replaced comes back', function () {
    $other = ($this->stocked)('5');

    ($this->correct)(correctionOf($this->invoice, firstLine: ['product_id' => $other->id]))->assertOk();

    expect([($this->stock)(), ($this->stock)($other)])->toBe(['10.0000', '1.0000']);
});

test('fixing an address does not fail because a product ran out', function () {
    currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)->handle($this->product, StockReason::Stocktake, '0', null, null));

    ($this->correct)(correctionOf($this->invoice, ['customer_details' => 'current']))->assertOk();

    expect(($this->stock)())->toBe('0.0000');
});

test('the stock is right when tracking was switched on or off since', function (bool $isTracked, string $stock) {
    $product = $isTracked ? productIn($this->company, ['track_stock' => false]) : $this->product;
    if ($isTracked) {
        ($this->makeInvoice)(['lines' => [($this->draftLine)(['product_id' => $product->id])]]);
        DB::table('products')->where('id', $product->id)->update(['track_stock' => true]);
        currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)->handle($product->fresh(), StockReason::OpeningBalance, '10', null, null));
    } else {
        DB::table('products')->where('id', $product->id)->update(['track_stock' => false]);
    }

    ($this->correct)(correctionOf($this->invoice, firstLine: ['quantity' => '3']))->assertOk();

    expect(($this->stock)($product))->toBe($stock);
})->with(['on' => [true, '7.0000'], 'off' => [false, '10.0000']]);

test('correcting twice and then cancelling gives back exactly what was taken', function () {
    $other = ($this->stocked)('5');
    ($this->correct)(correctionOf($this->invoice, firstLine: ['quantity' => '7']))->assertOk();
    ($this->refuseAgain)();
    ($this->correct)(correctionOf($this->invoice, firstLine: ['quantity' => '2', 'product_id' => $other->id]), 'key-2')->assertOk();
    ($this->refuseAgain)();
    // A change by hand with the number in its note stays.
    currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)->handle($other, StockReason::Receipt, '1', 'INV-000001', null));

    $this->postJson("{$this->url}/cancel", ['reason' => 'Wrong buyer'])->assertOk();

    expect([($this->stock)(), ($this->stock)($other)])->toBe(['10.0000', '6.0000'])
        ->and(DB::table('sales_document_corrections')->orderBy('id')->pluck('version')->all())->toBe([2, 3]);
});

test('a shortage undoes everything, names every line, and closes the lock', function () {
    $other = ($this->stocked)('5');
    $input = correctionOf($this->invoice, ['notes' => 'Corrected'], ['quantity' => '11']);
    $input['lines'][] = ($this->newLine)(['product_id' => $other->id, 'quantity' => '6']);

    ($this->assertNothingChanged)(fn () => ($this->correct)($input)->assertUnprocessable()->assertJsonValidationErrors([
        'lines.0.quantity' => 'Line 1: There is not enough stock. The current level is 10.',
        'lines.2.quantity' => 'Line 3: There is not enough stock. The current level is 5.',
    ]));
    // The same key still works, because nothing was corrected.
    ($this->correct)(correctionOf($this->invoice))->assertOk();
});

test('stock may go below zero when the company allows it', function () {
    DB::table('companies')->update(['allow_negative_stock' => true]);

    ($this->correct)(correctionOf($this->invoice, firstLine: ['quantity' => '11']))->assertOk();

    expect(($this->stock)())->toBe('-1.0000');
});

test('a failure at any point undoes everything', function (Closure $failOn) {
    $failOn();

    ($this->assertNothingChanged)(fn () => ($this->correct)(correctionOf($this->invoice, ['notes' => 'Corrected'], ['quantity' => '3']))->assertInternalServerError());
})->with([
    'the saved copy' => [fn () => SalesDocumentCorrection::created(fn () => throw new RuntimeException('Broken on purpose'))],
    'the attempt' => [fn () => MyInvoisSubmission::created(fn () => throw new RuntimeException('Broken on purpose'))],
    'the log' => [fn () => AuditLog::created(fn () => throw new RuntimeException('Broken on purpose'))],
]);

test('the lock is closed again after a correction', function () {
    ($this->correct)(correctionOf($this->invoice, ['notes' => 'Corrected']))->assertOk();
    ($this->refuseAgain)();

    expect(fn () => currentCompany()->runFor($this->company, fn () => $this->invoice->fresh()->forceFill(['notes' => 'Changed'])->save()))->toThrow(LogicException::class);
});

test('when the queue cannot be reached, the watchdog sends the corrected invoice later', function () {
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('Redis is down'));

    ($this->correct)(correctionOf($this->invoice))->assertOk()->assertJsonPath('data.status', 'queued');

    $lost = fn (): array => currentCompany()->runFor($this->company, fn () => SalesDocument::query()->tap(WaitingInvoices::lost(...))->pluck('id')->all());
    expect($lost())->toBe([]);
    $this->travel(6)->minutes();
    expect($lost())->toBe([$this->invoice->id]);
});
