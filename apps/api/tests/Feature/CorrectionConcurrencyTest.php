<?php

use App\Actions\ChangeStock;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\StockReason;
use App\Invoicing\DraftInvoices;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\Product;
use App\Models\SalesDocument;
use App\Models\User;
use App\MyInvois\AccessTokens;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\SimultaneousRequests;

// Not RefreshDatabase: the requests run in other processes, which only see what is committed.
uses(DatabaseTruncation::class);

// The rows of the last test stay behind, so whatever runs next has to start from a fresh database.
afterAll(function () {
    RefreshDatabaseState::$migrated = false;
});

const CORRECTIONS_AT_ONCE = 8;

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER, 'myinvois.token_store' => 'redis']);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->makeProduct = function (): Product {
        $product = productIn($this->company, ['track_stock' => true]);
        currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)
            ->handle($product, StockReason::OpeningBalance, '10', note: null, user: null));

        return $product;
    };
    $this->product = ($this->makeProduct)();
    $this->rate = taxRateIn($this->company, ['name' => 'Service tax', 'percentage' => '8.00']);
    $this->line = fn (Product $product, string $quantity = '4'): array => [
        'product_id' => $product->id, 'description' => 'Network cable', 'classification_code' => '022', 'unit_code' => 'MTR',
        'quantity' => $quantity, 'unit_price' => '10', 'discount' => '0', 'tax_rate_id' => $this->rate->id,
    ];
    $this->makeInvoice = function (?array $lines = null): SalesDocument {
        // The queue of the tests would send it at once.
        $invoice = Queue::fakeFor(fn (): SalesDocument => invalidIn($this->company, ['lines' => $lines ?? [($this->line)($this->product)]]));
        // Long ago, so that the next document need not wait.
        DB::table('myinvois_submissions')->update(['issued_at' => now()->subHour()]);

        return $invoice;
    };
    $this->invoice = ($this->makeInvoice)();
    currentCompany()->set($this->company);
    $this->connection = MyInvoisConnection::factory()->create();

    $this->log = (string) tempnam(sys_get_temp_dir(), 'lhdn');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $this->server = Process::env(['LOGIN_LOG' => $this->log, 'PHP_CLI_SERVER_WORKERS' => '4'])
        ->start([PHP_BINARY, '-S', $address, base_path('tests/Support/identity-server.php')]);

    $this->post = fn (string $action, array $body = [], ?string $key = null, ?SalesDocument $invoice = null): array => [
        'method' => 'POST', 'uri' => "/api/companies/{$this->company->id}/invoices/".($invoice ?? $this->invoice)->id."/{$action}",
        'headers' => $key === null ? [] : ['Idempotency-Key' => $key], 'body' => $body,
    ];
    $this->correct = fn (string $key, string $quantity, ?SalesDocument $invoice = null): array => ($this->post)(
        'correction', correctionOf($invoice ?? $this->invoice, firstLine: ['quantity' => $quantity]), $key, $invoice,
    );
    $this->send = fn (array $requests, bool $inOrder = false, string $table = 'sales_documents'): array => SimultaneousRequests::send(
        fn () => DB::table($table)->lockForUpdate()->get(),
        'limit 1 for update',
        $requests,
        $inOrder,
        ['MYINVOIS_TOKEN_STORE' => 'redis', 'MYINVOIS_IDENTITY_URL' => "http://{$address}", 'MYINVOIS_API_URL' => "http://{$address}"],
    );
    $this->submits = fn (): int => substr_count((string) file_get_contents($this->log), "submit\n");
    $this->stock = fn (?Product $product = null): string => DB::table('stock_levels')->where('product_id', ($product ?? $this->product)->id)->value('quantity');
    $this->status = fn (): string => DB::table('sales_documents')->where('id', $this->invoice->id)->value('status');
    $this->corrections = fn (): int => DB::table('sales_document_corrections')->count();
    $this->attempts = fn (): int => DB::table('myinvois_submissions')->where('sales_document_id', $this->invoice->id)->count();
});

afterEach(function () {
    $this->server->signal(SIGKILL);
    app(AccessTokens::class)->forget($this->connection->fresh());
    unlink($this->log);
});

test('the same correction many times at once happens once, and is sent once', function () {
    $answers = ($this->send)(array_fill(0, CORRECTIONS_AT_ONCE, ($this->correct)('key-1', '3')));

    expect(statuses($answers))->toBe([200 => CORRECTIONS_AT_ONCE])
        ->and(collect($answers)->pluck('body.data.number')->unique()->all())->toBe(['INV-000001'])
        ->and(collect($answers)->pluck('body.data.version')->unique()->all())->toBe([3])
        ->and([($this->corrections)(), ($this->attempts)(), ($this->submits)()])->toBe([1, 2, 1])
        ->and(DB::table('audit_logs')->where('action', 'corrected')->count())->toBe(1)
        ->and(($this->stock)())->toBe('7.0000');
});

test('of different corrections at once, one wins and the others are refused', function () {
    $answers = ($this->send)(array_map(
        fn (int $quantity): array => ($this->correct)("key-{$quantity}", (string) $quantity), range(1, CORRECTIONS_AT_ONCE),
    ));

    // One of them has the quantity that the invoice already had, which is a correction too.
    expect(statuses($answers))->toEqual([200 => 1, 409 => CORRECTIONS_AT_ONCE - 1])
        ->and([($this->corrections)(), ($this->attempts)(), ($this->submits)()])->toBe([1, 2, 1]);
    $winner = array_find_key($answers, fn (array $answer): bool => $answer['status'] === 200) + 1;
    expect(DB::table('sales_document_lines')->value('quantity'))->toBe("{$winner}.0000")
        ->and(($this->stock)())->toBe((10 - $winner).'.0000');
});

test('one key for two invoices at once corrects one, and says what is wrong with the other', function () {
    $other = ($this->makeInvoice)();

    $answers = ($this->send)([($this->correct)('key-1', '3'), ($this->correct)('key-1', '3', $other)]);

    expect(statuses($answers))->toEqual([200 => 1, 422 => 1])->and(($this->corrections)())->toBe(1)->and(($this->stock)())->toBe('3.0000');
    $refused = array_find($answers, fn (array $answer): bool => $answer['status'] === 422);
    expect($refused['body']['errors'])->toBe(['idempotency_key' => ['This Idempotency-Key was already used for another invoice.']]);
});

test('an invoice is never both corrected and cancelled', function (bool $correctsFirst) {
    $correct = ($this->correct)('key-1', '3');
    $cancel = ($this->post)('cancel', ['reason' => 'Wrong buyer']);

    $answers = ($this->send)($correctsFirst ? [$correct, $cancel] : [$cancel, $correct], inOrder: true);

    // Usually the first one wins, but MySQL does not promise that.
    [$corrected, $cancelled] = $correctsFirst ? $answers : array_reverse($answers);
    expect([$corrected['status'], $cancelled['status']])->toBeIn([[200, 409], [409, 200]])
        ->and(($this->status)() === 'cancelled')->toBe($cancelled['status'] === 200)
        ->and(($this->stock)())->toBe($cancelled['status'] === 200 ? '10.0000' : '7.0000')
        ->and(($this->submits)())->toBe($cancelled['status'] === 200 ? 0 : 1);
})->with(['correction first' => true, 'cancel first' => false]);

test('a payment at the same moment never ends above the corrected total', function (bool $correctsFirst) {
    // The whole invoice is paid, while the correction makes it cheaper.
    $correct = ($this->correct)('key-1', '1');
    $pay = ($this->post)('payments', ['amount' => '43.20', 'paid_on' => now()->toDateString(), 'method' => '03', 'reference' => null], 'pay-1');

    $answers = ($this->send)($correctsFirst ? [$correct, $pay] : [$pay, $correct], inOrder: true);

    [$corrected, $paid] = $correctsFirst ? $answers : array_reverse($answers);
    expect([$corrected['status'], $paid['status']])->toBeIn([[200, 422], [422, 200]])
        ->and(DB::table('sales_documents')->value('total_payable'))->toBe($corrected['status'] === 200 ? '10.80' : '43.20')
        ->and(DB::table('payments')->count())->toBe($paid['status'] === 200 ? 1 : 0);
})->with(['correction first' => true, 'payment first' => false]);

test('a rejected invoice that is corrected and sent again at once reaches LHDN once', function (bool $correctsFirst) {
    DB::table('sales_documents')->update(['status' => 'rejected']);
    DB::table('myinvois_submissions')->update(['status' => 'rejected', 'document_uuid' => null]);
    $correct = ($this->correct)('key-1', '3');
    $send = ($this->post)('send');

    $answers = ($this->send)($correctsFirst ? [$correct, $send] : [$send, $correct], inOrder: true);

    [$corrected, $sent] = $correctsFirst ? $answers : array_reverse($answers);
    // Sending an invoice that is already on its way is not a mistake.
    expect($sent['status'])->toBe(200)->and($corrected['status'])->toBeIn([200, 409])
        ->and([($this->submits)(), ($this->attempts)()])->toBe([1, 2])
        ->and(($this->corrections)())->toBe($corrected['status'] === 200 ? 1 : 0)
        ->and(($this->stock)())->toBe($corrected['status'] === 200 ? '7.0000' : '6.0000');
})->with(['correction first' => true, 'send first' => false]);

test('invoices with the same products in another order are corrected at once', function () {
    $second = ($this->makeProduct)();
    // They hold two of each product, so with the first invoice four and two are gone.
    $one = ($this->makeInvoice)([($this->line)($this->product, '1'), ($this->line)($second, '1')]);
    $two = ($this->makeInvoice)([($this->line)($second, '1'), ($this->line)($this->product, '1')]);
    $correct = function (SalesDocument $invoice, string $key): array {
        $input = correctionOf($invoice);
        $input['lines'] = array_map(fn (array $line): array => [...$line, 'quantity' => '3'], $input['lines']);

        return ($this->post)('correction', $input, $key, $invoice);
    };

    $answers = ($this->send)([$correct($one, 'key-1'), $correct($two, 'key-2')]);

    expect(statuses($answers))->toBe([200 => 2])->and([($this->stock)(), ($this->stock)($second)])->toBe(['0.0000', '4.0000']);
});

test('of a correction and a new invoice for the last stock, only one gets it', function () {
    // Six are left, and the correction needs them all in addition to its own four.
    $draft = app(DraftInvoices::class)->create([
        'customer_id' => $this->invoice->customer_id, 'due_date' => null, 'payment_terms' => null, 'notes' => null,
        'round_to_five_sen' => false, 'lines' => [($this->line)($this->product, '6')],
    ], User::query()->firstOrFail());
    $issue = ($this->post)('issue', ['version' => $draft->version], 'issue-1', $draft);

    $answers = ($this->send)([($this->correct)('key-1', '10'), $issue], table: 'stock_levels');

    expect(statuses($answers))->toEqual([200 => 1, 422 => 1])->and(($this->stock)())->toBe('0.0000');
});
