<?php

use App\Actions\ChangeStock;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\StockReason;
use App\Jobs\SubmitInvoice;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\Support\SimultaneousRequests;

// Not RefreshDatabase: the requests run in other processes, which only see what is committed.
uses(DatabaseTruncation::class);

// The rows of the last test stay behind, so whatever runs next has to start from a fresh database.
afterAll(function () {
    RefreshDatabaseState::$migrated = false;
});

const REQUESTS = 8;

const WAITS_FOR_INVOICE = 'from `sales_documents` where';
const WAITS_FOR_NUMBER = 'from `document_sequences` where';
const WAITS_TO_ADD_SEQUENCE = 'insert ignore into `document_sequences`';

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->url = "/api/companies/{$this->company->id}/invoices";
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    $this->send = fn (Closure $lock, string $statement, array $requests, bool $inOrder = false): array => SimultaneousRequests::send(
        $lock,
        $statement,
        $requests,
        $inOrder,
        // Nothing listens there, so the jobs find no LHDN and the invoices stay queued.
        ['MYINVOIS_IDENTITY_URL' => 'http://127.0.0.1:1'],
    );
    $this->customer = customerIn($this->company, CUSTOMER_DETAILS);
    $this->rate = taxRateIn($this->company, ['percentage' => '8.00']);
    $this->product = productIn($this->company, ['track_stock' => true]);

    $this->addStock = fn (string $quantity) => currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)
        ->handle($this->product, StockReason::OpeningBalance, $quantity, note: null, user: null));
    $this->input = fn (string $quantity = '1'): array => [
        'customer_id' => $this->customer->id, 'due_date' => null, 'payment_terms' => null, 'notes' => null,
        'round_to_five_sen' => false,
        'lines' => [[
            'product_id' => $this->product->id, 'description' => 'Network cable', 'classification_code' => '022',
            'unit_code' => 'MTR', 'quantity' => $quantity, 'unit_price' => '10', 'discount' => '0',
            'tax_rate_id' => $this->rate->id,
        ]],
    ];
    $this->draft = fn (string $quantity = '1'): string => $this->postJson($this->url, ($this->input)($quantity))
        ->assertCreated()->json('data.id');
    $this->drafts = fn (int $count): array => array_map(fn (): string => ($this->draft)(), range(1, $count));

    $this->issueRequest = fn (string $id, string $key): array => [
        'method' => 'POST', 'uri' => "{$this->url}/{$id}/issue", 'body' => ['version' => 1], 'headers' => ['Idempotency-Key' => $key],
    ];
    $this->saveRequest = fn (string $id, string $quantity): array => [
        'method' => 'PUT', 'uri' => "{$this->url}/{$id}", 'body' => [...($this->input)($quantity), 'version' => 1], 'headers' => [],
    ];

    $this->addSequence = fn () => DB::table('document_sequences')->insert([
        'id' => (string) str()->ulid(), 'company_id' => $this->company->id, 'document_type' => 'invoice', 'next_number' => 1,
    ]);
    $this->lockInvoice = fn (string $id): Closure => fn () => DB::table('sales_documents')->where('id', $id)->lockForUpdate()->first();
    $this->lockSequence = fn () => DB::table('document_sequences')->where('company_id', $this->company->id)->lockForUpdate()->first();

    // What must be true after any number of requests: every issued invoice has all of its parts, and nothing else has any.
    $this->assertConsistent = function (int $issued, string $stock): void {
        $numbers = DB::table('sales_documents')->where('status', 'queued')->orderBy('number')->pluck('number')->all();
        expect($numbers)->toBe($issued === 0 ? [] : array_map(fn (int $number): string => sprintf('INV-%06d', $number), range(1, $issued)))
            ->and(DB::table('stock_movements')->where('reason', 'sale')->orderBy('note')->pluck('note')->all())->toBe($numbers)
            ->and(DB::table('audit_logs')->count())->toBe($issued)
            ->and(DB::table('audit_logs')->distinct()->count('subject_id'))->toBe($issued)
            ->and((int) DB::table('document_sequences')->value('next_number'))->toBe($issued + 1)
            ->and(DB::table('stock_levels')->value('quantity'))->toBe($stock)
            ->and(bcadd((string) DB::table('stock_movements')->sum('quantity'), '0', 4))->toBe($stock);
    };
});

function jobsOf(array $answers): array
{
    return array_merge(...array_column($answers, 'jobs'));
}

test('the same request many times at once issues the invoice once, and every answer is that invoice', function () {
    ($this->addStock)('10');
    $id = ($this->draft)();

    $answers = ($this->send)(
        ($this->lockInvoice)($id),
        WAITS_FOR_INVOICE,
        array_fill(0, REQUESTS, ($this->issueRequest)($id, 'key-1')),
    );

    expect(statuses($answers))->toBe([200 => REQUESTS])
        ->and(array_unique(array_column($answers, 'body'), SORT_REGULAR))->toHaveCount(1)
        ->and($answers[0]['body']['data']['number'])->toBe('INV-000001')
        ->and(jobsOf($answers))->toBe([SubmitInvoice::class]);
    ($this->assertConsistent)(issued: 1, stock: '9.0000');
});

test('one invoice with different keys at once is issued once, and the others are refused', function () {
    ($this->addStock)('10');
    $id = ($this->draft)();

    $answers = ($this->send)(
        ($this->lockInvoice)($id),
        WAITS_FOR_INVOICE,
        array_map(fn (int $turn): array => ($this->issueRequest)($id, "key-{$turn}"), range(1, REQUESTS)),
    );

    expect(statuses($answers))->toBe([200 => 1, 409 => REQUESTS - 1])
        ->and(collect($answers)->pluck('body.reason')->filter()->unique()->values()->all())->toBe(['not_draft'])
        ->and(jobsOf($answers))->toBe([SubmitInvoice::class]);
    ($this->assertConsistent)(issued: 1, stock: '9.0000');
});

test('invoices issued at once get numbers without a gap or a duplicate', function () {
    ($this->addStock)('10');
    ($this->addSequence)();
    $ids = ($this->drafts)(REQUESTS);

    $answers = ($this->send)(
        $this->lockSequence,
        WAITS_FOR_NUMBER,
        array_map(fn (string $id): array => ($this->issueRequest)($id, "key-{$id}"), $ids),
    );

    expect(statuses($answers))->toBe([200 => REQUESTS])->and(jobsOf($answers))->toHaveCount(REQUESTS);
    ($this->assertConsistent)(issued: REQUESTS, stock: '2.0000');
});

test('the first invoices of a company can also be issued at once', function () {
    ($this->addStock)('10');
    $ids = ($this->drafts)(REQUESTS);

    $answers = ($this->send)(
        // There is no row to count the numbers yet, and adding it needs the company.
        fn () => DB::table('companies')->where('id', $this->company->id)->lockForUpdate()->first(),
        WAITS_TO_ADD_SEQUENCE,
        array_map(fn (string $id): array => ($this->issueRequest)($id, "key-{$id}"), $ids),
    );

    expect(statuses($answers))->toBe([200 => REQUESTS])->and(jobsOf($answers))->toHaveCount(REQUESTS);
    $this->assertDatabaseCount('document_sequences', 1);
    ($this->assertConsistent)(issued: REQUESTS, stock: '2.0000');
});

test('the last stock is sold once, and refused invoices use no number', function () {
    ($this->addStock)('5');
    ($this->addSequence)();
    $ids = ($this->drafts)(REQUESTS);

    $answers = ($this->send)(
        $this->lockSequence,
        WAITS_FOR_NUMBER,
        array_map(fn (string $id): array => ($this->issueRequest)($id, "key-{$id}"), $ids),
    );

    expect(statuses($answers))->toBe([200 => 5, 422 => 3])->and(jobsOf($answers))->toHaveCount(5);
    foreach (array_filter($answers, fn (array $answer): bool => $answer['status'] === 422) as $refused) {
        expect(array_keys($refused['body']['errors']))->toBe(['lines.0.quantity']);
    }
    $this->assertDatabaseCount('sales_documents', REQUESTS);
    expect(DB::table('sales_documents')->where('status', 'draft')->whereNull('number')->whereNull('issue_key')->count())->toBe(3);
    ($this->assertConsistent)(issued: 5, stock: '0.0000');
});

test('T-8: of two invoices for the last unit at once, one is issued and the other is refused for lack of stock', function () {
    ($this->addStock)('1');
    ($this->addSequence)();
    $ids = ($this->drafts)(2);

    $answers = ($this->send)(
        $this->lockSequence,
        WAITS_FOR_NUMBER,
        array_map(fn (string $id): array => ($this->issueRequest)($id, "key-{$id}"), $ids),
    );

    expect(statuses($answers))->toBe([200 => 1, 422 => 1])
        ->and(collect($answers)->firstWhere('status', 422)['body']['errors'])->toBe([
            'lines.0.quantity' => ['Line 1: There is not enough stock. The current level is 0.'],
        ])
        ->and(jobsOf($answers))->toBe([SubmitInvoice::class])
        ->and(DB::table('sales_documents')->where('status', 'draft')->whereNull('number')->count())->toBe(1);
    ($this->assertConsistent)(issued: 1, stock: '0.0000');
});

test('of issuing and saving at once only one happens, and the invoice is never a mix', function (bool $issuesFirst) {
    ($this->addStock)('10');
    ($this->addSequence)();
    $id = ($this->draft)('2');
    $issue = ($this->issueRequest)($id, 'key-1');
    $save = ($this->saveRequest)($id, '3');

    $answers = ($this->send)(
        ($this->lockInvoice)($id),
        WAITS_FOR_INVOICE,
        $issuesFirst ? [$issue, $save] : [$save, $issue],
        true,
    );

    expect(statuses($answers))->toBe([200 => 1, 409 => 1]);
    // Usually the first one wins, but MySQL does not promise that.
    $isIssued = DB::table('sales_documents')->value('status') === 'queued';
    $line = DB::table('sales_document_lines')->first(['quantity', 'total']);
    expect((array) $line)->toBe($isIssued ? ['quantity' => '2.0000', 'total' => '21.60'] : ['quantity' => '3.0000', 'total' => '32.40'])
        ->and(DB::table('sales_documents')->value('total_payable'))->toBe($line->total)
        ->and(DB::table('sales_documents')->value('version'))->toBe(2)
        ->and(jobsOf($answers))->toHaveCount($isIssued ? 1 : 0);
    ($this->assertConsistent)(issued: $isIssued ? 1 : 0, stock: $isIssued ? '8.0000' : '10.0000');
})->with(['issue first' => true, 'save first' => false]);

test('one key for two invoices at once issues one, and says what is wrong with the other', function () {
    ($this->addStock)('10');
    ($this->addSequence)();
    $ids = ($this->drafts)(2);

    $answers = ($this->send)(
        $this->lockSequence,
        WAITS_FOR_NUMBER,
        array_map(fn (string $id): array => ($this->issueRequest)($id, 'key-1'), $ids),
    );

    expect(statuses($answers))->toBe([200 => 1, 422 => 1])
        ->and(collect($answers)->firstWhere('status', 422)['body']['errors'])->toBe([
            'idempotency_key' => ['This Idempotency-Key was already used for another invoice.'],
        ]);
    ($this->assertConsistent)(issued: 1, stock: '9.0000');
});
