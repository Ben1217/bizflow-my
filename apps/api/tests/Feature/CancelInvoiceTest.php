<?php

use App\Actions\ChangeStock;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\StockReason;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const CANCEL_URL = 'https://api.myinvois.test/api/v1.0/documents/state/DOCUMENT1/state';

const CANCELLED_DETAILS_URL = 'https://api.myinvois.test/api/v1.0/documents/DOCUMENT1/details';

const CANCELLED_AT_LHDN = [
    'uuid' => 'DOCUMENT1', 'status' => 'Cancelled', 'cancelDateTime' => '2026-12-27T01:30:00Z', 'documentStatusReason' => 'Reason at LHDN',
];

beforeEach(function () {
    // LHDN found the invoice valid 8.5 hours ago, see validIn().
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);

    $this->product = productIn($this->company, ['sku' => 'CBL-001', 'track_stock' => true]);
    currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)
        ->handle($this->product, StockReason::OpeningBalance, '10', note: null, user: null));
    $rate = taxRateIn($this->company, ['name' => 'Service tax', 'percentage' => '8.00']);
    $line = fn (?string $product, string $quantity): array => [
        'product_id' => $product, 'description' => 'Network cable', 'classification_code' => '022', 'unit_code' => 'MTR',
        'quantity' => $quantity, 'unit_price' => '10', 'discount' => '0', 'tax_rate_id' => $rate->id,
    ];
    // Two lines of one product, and one without a product.
    $this->invoice = validIn($this->company, changes: ['lines' => [
        $line($this->product->id, '3'), $line(null, '1'), $line($this->product->id, '1.5'),
    ]]);
    $this->url = "/api/companies/{$this->company->id}/invoices/{$this->invoice->id}";
    $this->connection = currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());

    // The answers of LHDN, which a test may replace at any time.
    $this->login = fn () => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]);
    $this->answer = fn () => Http::response(['uuid' => 'DOCUMENT1', 'status' => 'Cancelled']);
    $this->details = fn () => throw new LogicException('Not asked for');
    Http::fake([
        '*/connect/token' => fn () => ($this->login)(),
        CANCEL_URL => fn () => ($this->answer)(),
        CANCELLED_DETAILS_URL => fn () => ($this->details)(),
    ]);
    $this->saysValid = fn () => Http::response(['uuid' => 'DOCUMENT1', 'status' => 'Valid', 'longId' => 'LONG1']);
    $this->refusal = fn (string $code, int $status = 400) => fn () => Http::response(['error' => ['errorCode' => $code, 'error' => 'No']], $status);
    // As the sandbox answered on 2026-12-28, which is not the shape that LHDN documents.
    $this->sandboxRefusal = fn (string $code) => fn () => Http::response(['error' => [
        'code' => 'ValidationError', 'message' => 'The document cannot be cancelled', 'target' => 'Update Document Status',
        'details' => [['code' => $code, 'target' => 'Document.UUID', 'message' => 'LHDN says no']],
    ]], 400);

    $this->cancel = fn (mixed $reason = 'Wrong buyer'): TestResponse => $this->postJson("{$this->url}/cancel", ['reason' => $reason]);
    $this->check = fn (): TestResponse => $this->postJson("{$this->url}/check");
    $this->row = fn (): stdClass => DB::table('sales_documents')->where('id', $this->invoice->id)->sole();
    $this->stock = fn (): string => DB::table('stock_levels')->where('product_id', $this->product->id)->value('quantity');
    $this->setStatus = fn (string $status) => DB::table('sales_documents')->where('id', $this->invoice->id)->update(['status' => $status]);
    $this->asked = fn (string $url): int => Http::recorded(fn (Request $request): bool => $request->url() === $url)->count();
    $this->actions = fn (): array => DB::table('audit_logs')->where('subject_id', $this->invoice->id)
        ->whereIn('action', ['cancel_requested', 'cancelled'])->orderBy('created_at')->pluck('action')->all();

    $this->assertUnchanged = function (): void {
        expect(($this->row)())->toMatchObject(['status' => 'valid', 'cancelled_at' => null])
            ->and(($this->stock)())->toBe('5.5000')
            ->and(($this->actions)())->not->toContain('cancelled');
    };
    $this->assertNothingPending = fn () => expect(($this->row)())->toMatchObject(['cancel_requested_at' => null, 'cancel_reason' => null]);
});

test('cancels a valid invoice at LHDN and in the app', function () {
    ($this->cancel)()->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancellation', [
            'until' => null, 'is_too_late' => false, 'requested_at' => null,
            'cancelled_at' => '2026-12-27T02:00:00.000000Z', 'reason' => 'Wrong buyer',
        ])
        ->assertJsonPath('data.lhdn.validation_link', null)
        ->assertJsonMissingPath('data.payment_status');

    Http::assertSent(fn (Request $request): bool => $request->url() === CANCEL_URL && $request->method() === 'PUT'
        && $request->hasHeader('Authorization', 'Bearer the-token')
        && $request->data() === ['status' => 'cancelled', 'reason' => 'Wrong buyer']);
    expect(($this->actions)())->toBe(['cancel_requested', 'cancelled'])
        ->and(DB::table('audit_logs')->where('action', 'cancelled')->value('user_id'))->toBe($this->user->id);
});

test('T-9: gives back exactly the stock that the invoice took, and only once', function () {
    expect(($this->stock)())->toBe('5.5000');

    ($this->cancel)()->assertOk();
    ($this->cancel)()->assertOk()->assertJsonPath('data.status', 'cancelled');

    expect(($this->stock)())->toBe('10.0000')
        ->and(($this->asked)(CANCEL_URL))->toBe(1)
        ->and(DB::table('stock_movements')->where('reason', 'sale_cancelled')->get())->toHaveCount(1)
        ->and(DB::table('stock_movements')->where('reason', 'sale_cancelled')->first())->toMatchObject([
            'quantity' => '4.5000', 'level_after' => '10.0000', 'note' => $this->invoice->number, 'user_id' => $this->user->id,
        ]);
});

test('gives back the stock after stock tracking was switched off', function () {
    DB::table('products')->where('id', $this->product->id)->update(['track_stock' => false]);

    ($this->cancel)()->assertOk();

    expect(($this->stock)())->toBe('10.0000');
});

test('gives back no stock that another invoice took', function () {
    currentCompany()->runFor($this->company, fn () => app(ChangeStock::class)
        ->handle($this->product, StockReason::Sale, '2', note: 'INV-999999', user: null));

    ($this->cancel)()->assertOk();

    expect(($this->stock)())->toBe('8.0000');
});

test('leaves a change by hand alone that has the number of the invoice in its note', function () {
    currentCompany()->runFor($this->company, function (): void {
        foreach ([[StockReason::Receipt, '4'], [StockReason::Damage, '1'], [StockReason::Stocktake, '7']] as [$reason, $quantity]) {
            app(ChangeStock::class)->handle($this->product, $reason, $quantity, note: $this->invoice->number, user: $this->user);
        }
    });
    expect(($this->stock)())->toBe('7.0000');

    ($this->cancel)()->assertOk();

    // Only the 4.5 that the invoice took come back.
    expect(($this->stock)())->toBe('11.5000');
});

test('gives back what the invoice still holds, also of a product that is no longer on its lines', function () {
    $removed = productIn($this->company, ['sku' => 'OLD-001', 'track_stock' => true]);
    $returned = productIn($this->company, ['sku' => 'OLD-002', 'track_stock' => true]);
    currentCompany()->runFor($this->company, function () use ($removed, $returned): void {
        $change = fn ($product, StockReason $reason, string $quantity) => app(ChangeStock::class)
            ->handle($product, $reason, $quantity, note: $this->invoice->number, user: null);
        // The invoice was corrected from 4.5 to 2, and had two other products before.
        $change($this->product, StockReason::SaleCancelled, '4.5');
        $change($this->product, StockReason::Sale, '2');
        foreach ([$removed, $returned] as $product) {
            app(ChangeStock::class)->handle($product, StockReason::OpeningBalance, '10', note: null, user: null);
            $change($product, StockReason::Sale, '3');
        }
        $change($returned, StockReason::SaleCancelled, '3');
    });
    $before = DB::table('stock_movements')->count();

    ($this->cancel)()->assertOk();

    expect(($this->stock)())->toBe('10.0000')
        ->and(DB::table('stock_levels')->whereIn('product_id', [$removed->id, $returned->id])->pluck('quantity')->all())->toBe(['10.0000', '10.0000'])
        // Nothing is written for the product that came back already.
        ->and(DB::table('stock_movements')->count())->toBe($before + 2);
});

test('an invalid or rejected invoice is cancelled only in the app', function (string $status) {
    ($this->setStatus)($status);

    ($this->cancel)()->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancellation.reason', 'Wrong buyer');

    expect(($this->stock)())->toBe('10.0000')->and(($this->actions)())->toBe(['cancelled']);
    Http::assertNothingSent();
})->with(['invalid', 'rejected']);

test('an invalid invoice can be cancelled without a connection and after 72 hours', function () {
    ($this->setStatus)('invalid');
    currentCompany()->runFor($this->company, fn () => $this->connection->delete());
    $this->travel(30)->days();

    ($this->cancel)()->assertOk()->assertJsonPath('data.status', 'cancelled');
});

test('no other invoice can be cancelled', function (string $status) {
    ($this->setStatus)($status);

    ($this->cancel)()->assertConflict()->assertJsonPath('message', 'This invoice cannot be cancelled now, because LHDN may be receiving or checking it.');

    expect(($this->row)()->status)->toBe($status)->and(($this->stock)())->toBe('5.5000');
    Http::assertNothingSent();
})->with(['queued', 'needs_reconciliation', 'submitted']);

test('a draft cannot be cancelled', function () {
    $draft = draftIn($this->company);

    $this->postJson("/api/companies/{$this->company->id}/invoices/{$draft->id}/cancel", ['reason' => 'x'])
        ->assertConflict()->assertJsonPath('message', 'A draft cannot be cancelled. Delete it instead.');
});

test('needs a reason that LHDN accepts', function (mixed $reason) {
    ($this->cancel)($reason)->assertUnprocessable()->assertJsonValidationErrors('reason');

    ($this->assertUnchanged)();
    Http::assertNothingSent();
})->with(['nothing' => [null], 'empty' => [''], 'spaces' => ['   '], 'too long' => [str_repeat('é', 301)], 'a list' => [['x']]]);

test('takes a reason of 300 characters, and no other field', function () {
    $this->postJson("{$this->url}/cancel", ['reason' => 'x', 'status' => 'valid'])->assertUnprocessable();

    ($this->cancel)(str_repeat('é', 300))->assertOk()->assertJsonPath('data.cancellation.reason', str_repeat('é', 300));
});

test('payments must be voided first', function (string $status) {
    ($this->setStatus)($status);
    $payment = paymentOf($this->invoice, ['amount' => '10.00']);

    ($this->cancel)()->assertConflict()->assertJsonPath('message', 'This invoice has payments. Void them first, and then cancel the invoice.');
    expect(($this->row)()->status)->toBe($status);
    Http::assertNothingSent();

    $this->postJson("{$this->url}/payments/{$payment->id}/void")->assertOk();
    ($this->cancel)()->assertOk()->assertJsonPath('data.status', 'cancelled');
})->with(['valid', 'invalid']);

test('72 hours count from when LHDN found it valid', function () {
    $this->travelTo('2026-12-29 17:30:00');
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.cancellation.until', '2026-12-29T17:30:00.000000Z')
        ->assertJsonPath('data.cancellation.is_too_late', false);

    $this->travelTo('2026-12-29 17:30:01');
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.cancellation.is_too_late', true);
    ($this->cancel)()->assertConflict()->assertJsonPath('message', 'LHDN allows cancelling only for 72 hours after it found the invoice valid.');
    Http::assertNothingSent();

    $this->travelTo('2026-12-29 17:30:00');
    ($this->cancel)()->assertOk();
});

test('LHDN decides when the time of validation is not known', function () {
    DB::table('myinvois_submissions')->update(['validated_at' => null]);
    $this->travel(30)->days();
    $this->answer = ($this->refusal)('OperationPeriodOver');

    ($this->cancel)()->assertConflict();

    expect(($this->asked)(CANCEL_URL))->toBe(1);
});

test('a clear refusal of LHDN leaves the invoice as it was', function (string $code, int $status, string $message) {
    $this->answer = ($this->refusal)($code, $status);

    expect(($this->cancel)()->assertConflict()->json('message'))->toContain($message);

    ($this->assertUnchanged)();
    ($this->assertNothingPending)();
})->with([
    'too late' => ['OperationPeriodOver', 400, 'only for 72 hours'],
    'referenced' => ['ActiveReferencingDocuments', 400, 'credit or debit note'],
    'of another taxpayer' => ['Forbidden', 403, 'LHDN refused to cancel this invoice: No'],
    'unknown' => ['NotFound', 404, 'LHDN refused to cancel this invoice: No'],
]);

test('understands a refusal in the shape of the sandbox', function (string $code, string $message) {
    $this->answer = ($this->sandboxRefusal)($code);

    ($this->cancel)()->assertConflict()->assertJsonPath('message', fn (string $text): bool => str_contains($text, $message));

    ($this->assertUnchanged)();
    ($this->assertNothingPending)();
})->with([
    'too late' => ['OperationPeriodOver', 'only for 72 hours'],
    'referenced' => ['ActiveReferencingDocuments', 'credit or debit note'],
    'another reason' => ['SomethingElse', 'LHDN says no'],
]);

test('finds out that LHDN cancelled it already, in the shape of the sandbox', function () {
    $this->answer = ($this->sandboxRefusal)('IncorrectState');
    $this->details = fn () => Http::response(CANCELLED_AT_LHDN);

    ($this->cancel)()->assertOk()->assertJsonPath('data.status', 'cancelled');

    expect(($this->stock)())->toBe('10.0000');
});

test('nothing is pending when LHDN did not look at the request', function (Closure $answer, int $status) {
    $this->answer = $answer;

    ($this->cancel)()->assertStatus($status);

    ($this->assertUnchanged)();
    ($this->assertNothingPending)();
})->with([
    'too many requests' => [fn () => Http::response('', 429, ['Retry-After' => '30']), 429],
    'token refused twice' => [fn () => Http::response('', 401), 502],
]);

test('says how long LHDN wants to wait', function (array $body, array $headers, string $wait) {
    $this->answer = fn () => Http::response($body, 429, $headers);

    ($this->cancel)()->assertTooManyRequests()->assertHeader('Retry-After', $wait);
})->with([
    'header' => [[], ['Retry-After' => '120'], '120'],
    'too short' => [[], ['Retry-After' => '30'], '60'],
    'message only' => [['message' => 'Invented words with 120 seconds'], [], '60'],
    'neither' => [[], [], '60'],
]);

test('logs in again when LHDN no longer accepts the token', function () {
    $answers = [401, 200];
    $this->answer = function () use (&$answers) {
        return Http::response(['uuid' => 'DOCUMENT1', 'status' => 'Cancelled'], array_shift($answers));
    };

    ($this->cancel)()->assertOk()->assertJsonPath('data.status', 'cancelled');
});

test('nothing is pending when the app could not log in', function (Closure $login, int $status) {
    $this->login = $login;

    ($this->cancel)()->assertStatus($status);

    ($this->assertUnchanged)();
    ($this->assertNothingPending)();
    expect(($this->asked)(CANCEL_URL))->toBe(0);
    $timeline = $this->getJson($this->url)->assertOk()->json('data.timeline');
    expect(array_slice($timeline, -2))->toBe([
        ['type' => 'cancel_requested', 'at' => '2026-12-27T02:00:00.000000Z', 'by' => $this->user->name],
        ['type' => 'cancel_not_sent', 'at' => '2026-12-27T02:00:00.000000Z', 'by' => null],
    ]);
})->with([
    'refused' => [fn () => Http::response(['error' => 'invalid_client'], 400), 409],
    'unavailable' => [fn () => Http::response('', 503), 502],
]);

test('needs a connection for a valid invoice', function () {
    currentCompany()->runFor($this->company, fn () => $this->connection->delete());

    ($this->cancel)()->assertConflict()->assertJsonPath('message', 'Connect this company to MyInvois first.');
});

dataset('unclear answers', [
    'no answer' => [fn () => Http::failedConnection()],
    'an error' => [fn () => Http::response('', 500)],
    'no JSON' => [fn () => Http::response('Hello')],
    'a wrong state' => [fn () => Http::response(['error' => ['errorCode' => 'IncorrectState', 'error' => 'No']], 400)],
]);

test('a lost answer is found when LHDN did cancel it', function (Closure $answer) {
    $this->answer = $answer;
    $this->details = fn () => Http::response(CANCELLED_AT_LHDN);

    ($this->cancel)()->assertOk()->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancellation.cancelled_at', '2026-12-27T01:30:00.000000Z')
        ->assertJsonPath('data.cancellation.reason', 'Reason at LHDN');

    expect(($this->stock)())->toBe('10.0000');
})->with('unclear answers');

test('an unclear cancellation stays visible and changes nothing else', function (Closure $answer) {
    $this->answer = $answer;
    $this->details = $this->saysValid;

    ($this->cancel)()->assertStatus(502);

    ($this->assertUnchanged)();
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.cancellation.requested_at', '2026-12-27T02:00:00.000000Z')
        ->assertJsonPath('data.cancellation.reason', 'Wrong buyer');
})->with('unclear answers');

test('an unclear cancellation is settled by asking again', function () {
    $this->answer = fn () => Http::failedConnection();
    $this->details = fn () => Http::failedConnection();
    ($this->cancel)()->assertStatus(502);

    // LHDN may still be busy with it, so "valid" means nothing yet.
    $this->details = $this->saysValid;
    ($this->check)()->assertOk()->assertJsonPath('data.cancellation.requested_at', '2026-12-27T02:00:00.000000Z');
    ($this->cancel)()->assertConflict()->assertJsonPath('message', 'This invoice is being cancelled. Check the status in a moment.');

    $this->travel(120)->seconds();
    ($this->check)()->assertOk()->assertJsonPath('data.cancellation.requested_at', null)->assertJsonPath('data.cancellation.reason', null);
    ($this->assertUnchanged)();

    $this->details = fn () => Http::response(CANCELLED_AT_LHDN);
    ($this->check)()->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(($this->stock)())->toBe('10.0000');
});

test('a second try finishes what the first one left unclear', function () {
    $this->answer = fn () => Http::failedConnection();
    $this->details = fn () => Http::failedConnection();
    ($this->cancel)('First')->assertStatus(502);
    $this->travel(120)->seconds();

    // The first one worked, so LHDN refuses the second.
    $this->answer = ($this->refusal)('IncorrectState');
    $this->details = fn () => Http::response([...CANCELLED_AT_LHDN, 'documentStatusReason' => 'First']);
    ($this->cancel)('Second')->assertOk()->assertJsonPath('data.cancellation.reason', 'First');
});

test('a try that never reached LHDN does not hide an unclear one', function (Closure $breaks) {
    $this->answer = fn () => Http::failedConnection();
    $this->details = fn () => Http::failedConnection();
    ($this->cancel)('First')->assertStatus(502);
    $this->travel(120)->seconds();

    $breaks->call($this);
    ($this->cancel)('Second');

    expect(($this->row)())->toMatchObject(['cancel_requested_at' => '2026-12-27 02:00:00', 'cancel_reason' => 'First']);
})->with([
    'too many requests' => [function () {
        $this->answer = fn () => Http::response('', 429);
    }],
    'refused, while the state is not known' => [function () {
        $this->answer = ($this->refusal)('OperationPeriodOver');
    }],
]);

test('a refusal settles an unclear try when LHDN still says valid', function () {
    $this->answer = fn () => Http::failedConnection();
    $this->details = fn () => Http::failedConnection();
    ($this->cancel)()->assertStatus(502);
    $this->travel(120)->seconds();

    $this->answer = ($this->refusal)('ActiveReferencingDocuments');
    $this->details = $this->saysValid;
    ($this->cancel)()->assertConflict();

    ($this->assertNothingPending)();
});

test('a crash after LHDN cancelled it leaves a trace, and the next check finishes it', function () {
    $crash = true;
    StockMovement::creating(function () use (&$crash): void {
        if ($crash) {
            throw new RuntimeException('Crash');
        }
    });
    ($this->cancel)()->assertServerError();
    expect(($this->row)())->toMatchObject(['status' => 'valid', 'cancel_requested_at' => '2026-12-27 02:00:00']);

    $crash = false;
    $this->details = fn () => Http::response(CANCELLED_AT_LHDN);
    $timeline = ($this->check)()->assertOk()->assertJsonPath('data.status', 'cancelled')->json('data.timeline');
    expect(($this->stock)())->toBe('10.0000')
        // The app finished it, and the user asked for it.
        ->and(array_column($timeline, 'type'))->toBe(['issued', 'cancelled'])
        ->and($timeline[1]['by'])->toBe($this->user->name);
});

test('a cancellation on the website of LHDN does not get the name of who asked in vain before', function () {
    $this->answer = ($this->refusal)('ActiveReferencingDocuments');
    ($this->cancel)()->assertConflict();
    $this->details = fn () => Http::response(CANCELLED_AT_LHDN);

    $timeline = ($this->check)()->assertOk()->assertJsonPath('data.status', 'cancelled')->json('data.timeline');

    expect(array_column($timeline, 'type'))->toBe(['issued', 'cancelled'])->and($timeline[1]['by'])->toBeNull();
});

test('an invoice that was cancelled on the website of LHDN is cancelled here too, with its payments', function () {
    paymentOf($this->invoice, ['amount' => '10.00']);
    $this->details = fn () => Http::response(CANCELLED_AT_LHDN);

    ($this->check)()->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancellation.reason', 'Reason at LHDN')
        ->assertJsonPath('data.amount_paid', '10.00')->assertJsonCount(1, 'data.payments');

    expect(($this->stock)())->toBe('10.0000')
        ->and(DB::table('audit_logs')->where('action', 'cancelled')->sole()->user_id)->toBeNull();
});

test('keeps a long or missing reason and a wrong time of LHDN within limits', function (mixed $reason, mixed $time, ?string $saved) {
    $this->details = fn () => Http::response([...CANCELLED_AT_LHDN, 'documentStatusReason' => $reason, 'cancelDateTime' => $time]);

    ($this->check)()->assertOk()->assertJsonPath('data.cancellation.reason', $saved)
        ->assertJsonPath('data.cancellation.cancelled_at', '2026-12-27T02:00:00.000000Z');
})->with([
    'too long' => [str_repeat('é', 400), null, str_repeat('é', 300)],
    'nothing' => [null, '0001-01-01T00:00:00Z', null],
    'lists' => [['x'], ['x'], null],
]);

test('a check of a valid invoice says so when LHDN cannot be asked', function () {
    $this->details = fn () => Http::failedConnection();

    ($this->check)()->assertStatus(502);

    ($this->assertUnchanged)();
});

test('no payment is recorded for a cancelled invoice, or while that is unclear', function () {
    $pay = fn (): TestResponse => $this->postJson("{$this->url}/payments", [
        'amount' => '1', 'paid_on' => '2026-12-27', 'method' => '01', 'reference' => null,
    ], ['Idempotency-Key' => 'pay-1']);
    $this->answer = fn () => Http::failedConnection();
    $this->details = $this->saysValid;
    ($this->cancel)()->assertStatus(502);
    $pay()->assertConflict()->assertJsonPath('reason', 'cancelled');

    $this->travel(120)->seconds();
    $this->answer = fn () => Http::response(['uuid' => 'DOCUMENT1', 'status' => 'Cancelled']);
    ($this->cancel)()->assertOk();
    $pay()->assertConflict()->assertJsonPath('reason', 'cancelled');
    $this->assertDatabaseCount('payments', 0);
});

test('a cancelled invoice is never sent, changed or deleted, but can be duplicated', function () {
    ($this->cancel)()->assertOk();
    Queue::fake();

    $this->postJson("{$this->url}/send")->assertConflict()->assertJsonPath('message', 'This invoice is cancelled, so it cannot be sent to LHDN.');
    $this->deleteJson($this->url, ['version' => ($this->row)()->version])->assertConflict();
    $this->postJson("{$this->url}/duplicate")->assertCreated()->assertJsonPath('data.status', 'draft');

    expect(($this->row)()->status)->toBe('cancelled');
    Queue::assertNothingPushed();
});

test('the list has cancelled invoices, without a payment status', function () {
    ($this->cancel)()->assertOk();

    $this->getJson("/api/companies/{$this->company->id}/invoices?status=cancelled")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.payment_status');
});

test('another company finds nothing to cancel', function () {
    $other = Company::factory()->create();
    $this->user->companies()->attach($other, ['role' => CompanyRole::Owner]);

    $this->postJson("/api/companies/{$other->id}/invoices/{$this->invoice->id}/cancel", ['reason' => 'x'])->assertNotFound();

    ($this->assertUnchanged)();
});

test('the reason is in no log', function () {
    $logged = '';
    Event::listen(function (MessageLogged $event) use (&$logged): void {
        $logged .= $event->message.json_encode($event->context);
    });
    $this->answer = fn () => Http::response('', 500);
    $this->details = $this->saysValid;
    ($this->cancel)('Secret of Ali');
    $this->travel(120)->seconds();
    $this->answer = fn () => Http::response(['status' => 'Cancelled']);
    ($this->cancel)('Secret of Ali')->assertOk();

    expect($logged.json_encode(DB::table('audit_logs')->get()))->not->toContain('Secret of Ali');
});

test('at most ten tries a minute', function () {
    foreach (range(1, 10) as $ignored) {
        ($this->cancel)('')->assertUnprocessable();
    }

    ($this->cancel)()->assertTooManyRequests();
});

test('the database refuses a cancelled invoice without its time, and the other way round', function (array $changes) {
    expect(fn () => DB::table('sales_documents')->where('id', $this->invoice->id)->update($changes))->toThrow(QueryException::class);
})->with([[['status' => 'cancelled']], [['cancelled_at' => '2026-12-27 02:00:00']]]);

test('nothing else of an issued invoice can change with it', function () {
    currentCompany()->runFor($this->company, fn () => SalesDocument::query()->findOrFail($this->invoice->id)
        ->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'notes' => 'New'])->save());
})->throws(LogicException::class);
