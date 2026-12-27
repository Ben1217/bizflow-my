<?php

use App\Actions\ChangeStock;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\StockReason;
use App\Models\Company;
use App\Models\MyInvoisConnection;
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

const CANCELS_AT_ONCE = 8;

beforeEach(function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER, 'myinvois.token_store' => 'redis']);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $product = productIn($this->company, ['track_stock' => true]);
    currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)
        ->handle($product, StockReason::OpeningBalance, '10', note: null, user: null));
    $rate = taxRateIn($this->company, ['name' => 'Service tax', 'percentage' => '8.00']);

    $this->makeInvoice = function (string $submissionUid = 'SUBMISSION1') use ($product, $rate): void {
        $this->invoice = validIn($this->company, [
            'submission_uid' => $submissionUid, 'document_uuid' => "DOCUMENT-{$submissionUid}", 'validated_at' => now(),
        ], ['lines' => [[
            'product_id' => $product->id, 'description' => 'Network cable', 'classification_code' => '022', 'unit_code' => 'MTR',
            'quantity' => '4', 'unit_price' => '10', 'discount' => '0', 'tax_rate_id' => $rate->id,
        ]]]);
        $this->url = "/api/companies/{$this->company->id}/invoices/{$this->invoice->id}";
    };
    currentCompany()->set($this->company);
    $this->connection = MyInvoisConnection::factory()->create();

    $this->log = (string) tempnam(sys_get_temp_dir(), 'lhdn');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $this->server = Process::env(['LOGIN_LOG' => $this->log, 'PHP_CLI_SERVER_WORKERS' => '4'])
        ->start([PHP_BINARY, '-S', $address, base_path('tests/Support/identity-server.php')]);

    $this->post = fn (string $action, array $body = [], array $headers = []): array => [
        'method' => 'POST', 'uri' => "{$this->url}/{$action}", 'headers' => $headers, 'body' => $body,
    ];
    $this->send = fn (array $requests, bool $inOrder = false): array => SimultaneousRequests::send(
        fn () => DB::table('sales_documents')->where('id', $this->invoice->id)->lockForUpdate()->first(),
        'limit 1 for update',
        $requests,
        $inOrder,
        ['MYINVOIS_TOKEN_STORE' => 'redis', 'MYINVOIS_IDENTITY_URL' => "http://{$address}", 'MYINVOIS_API_URL' => "http://{$address}"],
    );
    $this->calls = fn (string $call): int => substr_count((string) file_get_contents($this->log), "{$call}\n");
    $this->status = fn (): string => DB::table('sales_documents')->where('id', $this->invoice->id)->value('status');
    $this->assertStockReturnedOnce = fn () => expect(DB::table('stock_levels')->value('quantity'))->toBe('10.0000')
        ->and(DB::table('stock_movements')->where('reason', 'sale_cancelled')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'cancelled')->count())->toBe(1);
});

afterEach(function () {
    $this->server->signal(SIGKILL);
    app(AccessTokens::class)->forget($this->connection->fresh());
    unlink($this->log);
});

test('of many requests to cancel at once, LHDN gets one, and the stock comes back once', function () {
    ($this->makeInvoice)();

    $answers = ($this->send)(array_fill(0, CANCELS_AT_ONCE, ($this->post)('cancel', ['reason' => 'Wrong buyer'])));

    // The others see that it is being cancelled, or that it already is.
    $answers = statuses($answers);
    expect(array_diff(array_keys($answers), [200, 409]))->toBe([])
        ->and($answers[200])->toBeGreaterThanOrEqual(1)
        ->and(($this->status)())->toBe('cancelled')
        ->and(($this->calls)('cancel'))->toBe(1);
    ($this->assertStockReturnedOnce)();
});

test('checks that find it cancelled at the same moment return the stock once', function () {
    ($this->makeInvoice)('CANCELLED1');
    // Each request has its answer from LHDN when it waits for the invoice.
    $answers = ($this->send)(array_fill(0, CANCELS_AT_ONCE, ($this->post)('check')));

    expect(statuses($answers))->toBe([200 => CANCELS_AT_ONCE])->and(($this->status)())->toBe('cancelled');
    ($this->assertStockReturnedOnce)();
});

test('an invoice is never both paid and cancelled', function (bool $cancelsFirst) {
    ($this->makeInvoice)();
    $cancel = ($this->post)('cancel', ['reason' => 'Wrong buyer']);
    $pay = ($this->post)('payments', ['amount' => '1', 'paid_on' => now()->toDateString(), 'method' => '03', 'reference' => null], ['Idempotency-Key' => 'key-1']);

    $answers = ($this->send)($cancelsFirst ? [$cancel, $pay] : [$pay, $cancel], inOrder: true);

    // Usually the first one wins, but MySQL does not promise that.
    [$cancelled, $paid] = $cancelsFirst ? $answers : array_reverse($answers);
    expect([$cancelled['status'], $paid['status']])->toBeIn([[200, 409], [409, 200]])
        ->and(($this->status)())->toBe($cancelled['status'] === 200 ? 'cancelled' : 'valid')
        ->and(DB::table('payments')->count())->toBe($paid['status'] === 200 ? 1 : 0);
})->with(['cancel first' => true, 'payment first' => false]);

test('a rejected invoice is never both cancelled and sent again', function (bool $cancelsFirst) {
    ($this->makeInvoice)();
    DB::table('sales_documents')->update(['status' => 'rejected']);
    DB::table('myinvois_submissions')->update(['status' => 'rejected', 'document_uuid' => null]);
    $cancel = ($this->post)('cancel', ['reason' => 'Wrong buyer']);
    $send = ($this->post)('send');

    $answers = ($this->send)($cancelsFirst ? [$cancel, $send] : [$send, $cancel], inOrder: true);

    [$cancelled, $sent] = $cancelsFirst ? $answers : array_reverse($answers);
    expect([$cancelled['status'], $sent['status']])->toBeIn([[200, 409], [409, 200]])
        ->and(($this->status)() === 'cancelled')->toBe($cancelled['status'] === 200)
        ->and(($this->calls)('submit'))->toBe($sent['status'] === 200 ? 1 : 0);
})->with(['cancel first' => true, 'send first' => false]);
