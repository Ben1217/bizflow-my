<?php

use App\Actions\ChangeStock;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\StockReason;
use App\Jobs\FetchValidationResult;
use App\Jobs\SubmitInvoice;
use App\Mail\InvoiceNeedsYou;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\SalesDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const NOTE_API = 'https://api.myinvois.test/api/v1.0';

const NOTE_REASONS = [['code' => 'CF321', 'message' => 'Issue date is wrong']];

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    // The jobs are run by hand.
    Queue::fake([SubmitInvoice::class, FetchValidationResult::class]);
    Mail::fake();
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    $this->base = "/api/companies/{$this->company->id}";

    $this->product = productIn($this->company, ['sku' => 'CBL-001', 'name' => 'Network cable', 'track_stock' => true]);
    $this->moveStock = fn (StockReason $reason, string $quantity) => currentCompany()->runFor(
        $this->company, fn () => app(ChangeStock::class)->handle($this->product, $reason, $quantity, note: null, user: null),
    );
    ($this->moveStock)(StockReason::OpeningBalance, '10');
    $rate = taxRateIn($this->company, ['name' => 'Service tax', 'tax_type_code' => '02', 'percentage' => '8.00']);
    // 5 units of RM 10.00 with 8% tax, so RM 54.00. The stock is then 5.
    $this->invoice = validIn($this->company, ['document_uuid' => 'ORIGINAL1', 'validated_at' => now()], ['lines' => [[
        'product_id' => $this->product->id, 'description' => 'Network cable', 'classification_code' => '022', 'unit_code' => 'MTR',
        'quantity' => '5', 'unit_price' => '10', 'discount' => '0', 'tax_rate_id' => $rate->id,
    ]]]);
    $this->stock = fn (): string => DB::table('stock_levels')->where('product_id', $this->product->id)->value('quantity');

    // A credit note for 2 returned units, or a debit note for RM 20.00. Both are RM 21.60 with tax.
    $this->issue = fn (string $kind, string $key = 'note-1', ?array $line = null): TestResponse => $this->postJson(
        "{$this->base}/invoices/{$this->invoice->id}/{$kind}s",
        ['reason' => 'Damaged', 'lines' => [$line ?? ($kind === 'credit-note'
            ? ['line' => 1, 'quantity' => '2', 'goods_returned' => true]
            : ['line' => 1, 'amount' => '20'])]],
        ['Idempotency-Key' => $key],
    );
    $this->url = fn (string $kind, string $id): string => "{$this->base}/{$kind}s/{$id}";
    $this->shown = fn (string $kind, string $id): array => $this->getJson(($this->url)($kind, $id))->assertOk()->json('data');
    $this->act = fn (string $kind, string $id, string $action): TestResponse => $this->postJson(
        ($this->url)($kind, $id)."/{$action}", $action === 'cancel' ? ['reason' => 'Entered by mistake'] : [],
    );
    $this->shownInvoice = fn (): array => $this->getJson("{$this->base}/invoices/{$this->invoice->id}")->assertOk()->json('data');

    // The answers of LHDN, which a test may replace at any time.
    $this->submitted = fn (Request $request) => Http::response([
        'submissionUid' => 'SUBMISSION2', 'rejectedDocuments' => [],
        'acceptedDocuments' => [['uuid' => 'NOTE1', 'invoiceCodeNumber' => $request->data()['documents'][0]['codeNumber']]],
    ], 202);
    $this->rejected = fn (Request $request) => Http::response(['submissionUid' => null, 'acceptedDocuments' => [], 'rejectedDocuments' => [[
        'invoiceCodeNumber' => $request->data()['documents'][0]['codeNumber'], 'error' => ['code' => '2', 'details' => NOTE_REASONS],
    ]]], 202);
    $this->result = fn () => Http::response(['overallStatus' => 'Valid', 'documentSummary' => [
        ['uuid' => 'NOTE1', 'status' => 'Valid', 'longId' => 'LONG2', 'dateTimeValidated' => '2026-12-27T02:00:03Z'],
    ]]);
    $this->details = fn () => throw new LogicException('Not asked for');
    $this->search = fn () => throw new LogicException('Not asked for');
    $this->cancelAnswer = fn () => Http::response(['uuid' => 'NOTE1', 'status' => 'Cancelled']);
    Http::fake([
        '*/connect/token' => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]),
        NOTE_API.'/documentsubmissions/' => fn (Request $request) => ($this->submitted)($request),
        NOTE_API.'/documentsubmissions/SUBMISSION2*' => fn () => ($this->result)(),
        NOTE_API.'/documents/search*' => fn () => ($this->search)(),
        NOTE_API.'/documents/NOTE1/details' => fn () => ($this->details)(),
        NOTE_API.'/documents/state/NOTE1/state' => fn () => ($this->cancelAnswer)(),
    ]);
    $this->asked = fn (string $path): int => Http::recorded(fn (Request $request): bool => str_starts_with($request->url(), NOTE_API.$path))->count();
    $this->isInvalid = function (): void {
        $this->result = fn () => Http::response(['overallStatus' => 'Invalid', 'documentSummary' => [['uuid' => 'NOTE1', 'status' => 'Invalid']]]);
        $this->details = fn () => Http::response(['uuid' => 'NOTE1', 'status' => 'Invalid', 'validationResults' => ['validationSteps' => [
            ['status' => 'Invalid', 'error' => ['errorCode' => 'CF321', 'error' => 'Issue date is wrong']],
        ]]]);
    };

    $this->jobs = fn (string $job, string $id): int => Queue::pushed($job, fn (object $pushed): bool => $pushed->invoiceId === $id)->count();
    // Runs a job as a worker does.
    $this->work = function (string $job, string $id, int $attempt = 1): object {
        $job = (new $job($this->company->id, $id))->withFakeQueueInteractions();
        $job->job->attempts = $attempt;
        app()->call([$job, 'handle']);

        return $job;
    };
    $this->issueAndFinish = function (string $kind, string $key = 'note-1', ?array $line = null): string {
        $id = ($this->issue)($kind, $key, $line)->assertCreated()->json('data.id');
        ($this->work)(SubmitInvoice::class, $id);
        // The first check is five seconds later.
        $this->travel(5)->seconds();
        ($this->work)(FetchValidationResult::class, $id);

        return $id;
    };
    $this->refuse = function (string $how, string $kind): string {
        $how === 'rejected' ? $this->submitted = $this->rejected : ($this->isInvalid)();

        return ($this->issueAndFinish)($kind);
    };
});

dataset('both kinds', ['credit note' => 'credit-note', 'debit note' => 'debit-note']);

dataset('both refusals', ['rejected at once' => 'rejected', 'found invalid later' => 'invalid']);

/*
 * Sending
 */

test('a new note goes to LHDN by itself, and names the original invoice', function (string $kind, string $number, string $code) {
    $id = ($this->issue)($kind)->assertCreated()->assertJsonPath('data.status', 'queued')->json('data.id');
    Queue::assertPushed(SubmitInvoice::class, fn (SubmitInvoice $job): bool => $job->invoiceId === $id && $job->companyId === $this->company->id);

    ($this->work)(SubmitInvoice::class, $id);

    [$request] = Http::recorded(fn (Request $request): bool => $request->url() === NOTE_API.'/documentsubmissions/')->sole();
    $document = json_decode(base64_decode($request->data()['documents'][0]['document']), true)['Invoice'][0];
    expect($request->data()['documents'][0]['codeNumber'])->toBe($number)
        ->and($document['ID'])->toBe([['_' => $number]])
        ->and($document['InvoiceTypeCode'][0]['_'])->toBe($code)
        ->and($document['BillingReference'])->toBe([['InvoiceDocumentReference' => [['ID' => [['_' => $this->invoice->number]], 'UUID' => [['_' => 'ORIGINAL1']]]]]])
        ->and(($this->shown)($kind, $id))->toMatchArray(['status' => 'submitted']);
    Queue::assertPushed(FetchValidationResult::class, fn (FetchValidationResult $job): bool => $job->invoiceId === $id);
})->with([
    'credit note' => ['credit-note', 'CN-000001', '02'],
    'debit note' => ['debit-note', 'DN-000001', '03'],
]);

test('a valid note shows its LHDN ID, its link and until when it can be cancelled', function (string $kind) {
    $id = ($this->issueAndFinish)($kind);

    $note = ($this->shown)($kind, $id);
    expect($note)->toMatchArray([
        'status' => 'valid', 'cancellable_until' => '2026-12-30T02:00:03.000000Z', 'is_too_late_to_cancel' => false, 'cancel_requested_at' => null,
    ])
        ->and($note['lhdn'])->toMatchArray(['is_connected' => true, 'uuid' => 'NOTE1', 'validated_at' => '2026-12-27T02:00:03.000000Z', 'errors' => [], 'attention' => null])
        ->and($note['lhdn']['validation_link'])->toEndWith('/NOTE1/share/LONG2')
        ->and(DB::table('audit_logs')->where('subject_id', $id)->where('subject_type', str_replace('-', '_', $kind))->orderBy('created_at')->orderBy('id')->pluck('action')->all())
        ->toBe(['issued', 'sent', 'submitted', 'valid'])
        // The invoice is another document, and nothing about it changes at LHDN.
        ->and(($this->shownInvoice)()['status'])->toBe('valid');
})->with('both kinds');

test('after a lost answer it searches for the right kind of document first, and never sends the note twice', function (string $kind, string $number, string $code) {
    $this->submitted = fn () => Http::failedConnection();
    $id = ($this->issue)($kind)->json('data.id');
    ($this->work)(SubmitInvoice::class, $id);
    $this->travel(1)->hours();
    $this->search = fn () => Http::response([
        'result' => [['uuid' => 'NOTE1', 'submissionUid' => 'SUBMISSION2', 'internalId' => $number]], 'metadata' => ['totalPages' => 1],
    ]);

    ($this->work)(SubmitInvoice::class, $id, 2);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/documents/search') && $request->data()['documentType'] === $code);
    expect(($this->asked)('/documentsubmissions/'))->toBe(1)
        ->and(($this->shown)($kind, $id))->toMatchArray(['status' => 'submitted']);
})->with([
    'credit note' => ['credit-note', 'CN-000001', '02'],
    'debit note' => ['debit-note', 'DN-000001', '03'],
]);

test('a note from before the app sent notes waits for the button', function (string $kind) {
    $id = ($this->issue)($kind)->json('data.id');
    DB::table('sales_documents')->where('id', $id)->update(['status' => 'not_sent', 'queued_at' => null]);
    $this->travel(1)->hours();
    $this->artisan('myinvois:resume-lost-jobs')->assertSuccessful();
    expect(($this->jobs)(SubmitInvoice::class, $id))->toBe(1)
        ->and(($this->shown)($kind, $id)['lhdn']['attention'])->toBeNull();

    ($this->act)($kind, $id, 'send')->assertOk()->assertJsonPath('data.status', 'queued');

    expect(($this->jobs)(SubmitInvoice::class, $id))->toBe(2);
    ($this->work)(SubmitInvoice::class, $id);
    expect(($this->shown)($kind, $id)['status'])->toBe('submitted')
        ->and(DB::table('audit_logs')->where('subject_id', $id)->where('action', 'send_requested')->value('user_id'))->toBe($this->user->id);
})->with('both kinds');

test('the watchdog starts the lost job of a note again', function (string $kind) {
    $id = ($this->issue)($kind)->json('data.id');
    $this->travel(10)->minutes();

    $this->artisan('myinvois:resume-lost-jobs')->assertSuccessful();
    expect(($this->jobs)(SubmitInvoice::class, $id))->toBe(2);

    ($this->work)(SubmitInvoice::class, $id);
    $this->travel(2)->hours();
    $this->artisan('myinvois:resume-lost-jobs')->assertSuccessful();
    // One from sending it, and one from the watchdog.
    expect(($this->jobs)(FetchValidationResult::class, $id))->toBe(2);
})->with('both kinds');

test('the button asks LHDN for the result of a note', function (string $kind) {
    $id = ($this->issue)($kind)->json('data.id');
    ($this->work)(SubmitInvoice::class, $id);

    ($this->act)($kind, $id, 'check')->assertOk()->assertJsonPath('data.status', 'valid')->assertJsonPath('data.lhdn.uuid', 'NOTE1');
})->with('both kinds');

test('a company without a connection cannot issue a note, as with invoices', function (string $kind) {
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::query()->delete());

    ($this->issue)($kind)->assertConflict()->assertJsonPath('message', 'Connect this company to MyInvois first, because the '.str_replace('-', ' ', $kind).' is sent to LHDN.');

    expect(DB::table('sales_documents')->count())->toBe(1);
})->with('both kinds');

test('a note of a cancelled invoice is not sent', function (string $kind) {
    $id = ($this->issue)($kind)->json('data.id');
    DB::table('sales_documents')->where('id', $id)->update(['status' => 'not_sent']);
    DB::table('sales_documents')->where('id', $this->invoice->id)->update(['status' => 'cancelled', 'cancelled_at' => now()]);

    ($this->act)($kind, $id, 'send')->assertConflict()
        ->assertJsonPath('message', "Invoice {$this->invoice->number} is cancelled, so its ".str_replace('-', ' ', $kind).' cannot be sent to LHDN.');
    ($this->act)($kind, $id, 'cancel')->assertOk();
})->with('both kinds');

/*
 * Refused by LHDN
 */

test('a refused note says why and still counts, until it is cancelled and a new one is issued', function (string $kind, string $how) {
    $counted = $kind === 'credit-note' ? 'amount_credited' : 'amount_debited';
    $listed = str_replace('-', '_', $kind).'s';
    $id = ($this->refuse)($how, $kind);

    $note = ($this->shown)($kind, $id);
    expect($note)->toMatchArray(['status' => $how])
        ->and($note['lhdn']['errors'])->toBe(NOTE_REASONS)
        ->and(($this->shownInvoice)()[$counted])->toBe('21.60')
        ->and(($this->shownInvoice)()[$listed][0]['status'])->toBe($how);

    // Cancelled only here, because LHDN has no valid document of it.
    ($this->act)($kind, $id, 'cancel')->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancel_reason', 'Entered by mistake');
    expect(($this->asked)('/documents/state'))->toBe(0)
        ->and(($this->shownInvoice)()[$counted])->toBe('0.00')
        ->and(($this->stock)())->toBe('5.0000');

    $this->submitted = fn (Request $request) => Http::response([
        'submissionUid' => 'SUBMISSION2', 'acceptedDocuments' => [['uuid' => 'NOTE2', 'invoiceCodeNumber' => $request->data()['documents'][0]['codeNumber']]],
    ], 202);
    $this->result = fn () => Http::response(['overallStatus' => 'Valid', 'documentSummary' => [['uuid' => 'NOTE2', 'status' => 'Valid', 'longId' => 'LONG2']]]);
    $new = ($this->issueAndFinish)($kind, 'note-2');

    expect(($this->shown)($kind, $new))->toMatchArray(['status' => 'valid'])
        ->and(($this->shown)($kind, $new)['number'])->toEndWith('-000002')
        ->and(($this->shownInvoice)()[$counted])->toBe('21.60')
        ->and(array_column(($this->shownInvoice)()[$listed], 'status'))->toBe(['cancelled', 'valid']);
})->with('both kinds')->with('both refusals');

test('a refused note is not sent again, because a new one takes its place', function (string $kind, string $how) {
    $id = ($this->refuse)($how, $kind);
    expect(($this->jobs)(SubmitInvoice::class, $id))->toBe(1);

    ($this->act)($kind, $id, 'send')->assertConflict()
        ->assertJsonPath('message', 'LHDN refused this '.str_replace('-', ' ', $kind).'. Cancel it, and then issue a new one.');

    expect(($this->jobs)(SubmitInvoice::class, $id))->toBe(1);
})->with('both kinds')->with('both refusals');

test('the person who issued a refused note gets an email that links to it and says what to do', function (string $kind, string $how, string $label) {
    $noun = str_replace('-', ' ', $kind);
    $id = ($this->refuse)($how, $kind);

    Mail::assertSent(InvoiceNeedsYou::class, 1);
    Mail::assertSent(InvoiceNeedsYou::class, function (InvoiceNeedsYou $mail) use ($kind, $noun, $id, $label): bool {
        $mail->assertHasSubject(ucfirst($noun).' '.($kind === 'credit-note' ? 'CN' : 'DN')."-000001: {$label}");
        $mail->assertSeeInText("/companies/{$this->company->id}/{$kind}s/{$id}");
        $mail->assertSeeInText('Cancel it, and then issue a new one.');
        $mail->assertDontSeeInText('invoice');
        $mail->assertDontSeeInText('Issue date is wrong');

        return $mail->hasTo($this->user->email);
    });
})->with('both kinds')->with(['rejected' => ['rejected', 'Rejected'], 'invalid' => ['invalid', 'Invalid']]);

/*
 * Cancelling
 */

test('a note that LHDN may be receiving or checking cannot be cancelled', function (string $kind, string $status) {
    $id = ($this->issue)($kind)->json('data.id');
    DB::table('sales_documents')->where('id', $id)->update(['status' => $status]);

    ($this->act)($kind, $id, 'cancel')->assertConflict()
        ->assertJsonPath('message', 'This '.str_replace('-', ' ', $kind).' cannot be cancelled now, because LHDN may be receiving or checking it.');

    expect(($this->shown)($kind, $id)['status'])->toBe($status);
})->with('both kinds')->with(['queued', 'submitted', 'needs_reconciliation']);

test('a valid note is cancelled at LHDN too, and then its invoice can be', function (string $kind) {
    $id = ($this->issueAndFinish)($kind);
    expect(($this->stock)())->toBe($kind === 'credit-note' ? '7.0000' : '5.0000');
    $this->postJson("{$this->base}/invoices/{$this->invoice->id}/cancel", ['reason' => 'Wrong buyer'])->assertConflict()
        ->assertJsonPath('message', 'This invoice has a '.str_replace('-', ' ', $kind).'. Cancel '.($kind === 'credit-note' ? 'CN' : 'DN').'-000001 first, and then cancel the invoice.');

    ($this->act)($kind, $id, 'cancel')->assertOk()
        ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancelled_at', '2026-12-27T02:00:05.000000Z');
    // Asking twice is not a mistake.
    ($this->act)($kind, $id, 'cancel')->assertOk();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request->url() === NOTE_API.'/documents/state/NOTE1/state'
        && $request->data() === ['status' => 'cancelled', 'reason' => 'Entered by mistake']);
    expect(($this->asked)('/documents/state'))->toBe(1)
        ->and(($this->stock)())->toBe('5.0000')
        ->and(($this->shownInvoice)())->toMatchArray(['amount_credited' => '0.00', 'amount_debited' => '0.00', 'balance' => '54.00'])
        ->and(DB::table('audit_logs')->where('subject_id', $id)->whereIn('action', ['cancel_requested', 'cancelled'])->orderBy('created_at')->pluck('action')->all())
        ->toBe(['cancel_requested', 'cancelled']);

    Http::fake([NOTE_API.'/documents/state/ORIGINAL1/state' => Http::response(['uuid' => 'ORIGINAL1', 'status' => 'Cancelled'])]);
    $this->postJson("{$this->base}/invoices/{$this->invoice->id}/cancel", ['reason' => 'Wrong buyer'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(($this->stock)())->toBe('10.0000');
})->with('both kinds');

test('after 72 hours a valid note can no longer be cancelled, and LHDN is not asked', function (string $kind) {
    $id = ($this->issueAndFinish)($kind);
    $this->travelTo('2026-12-30 02:00:04');

    expect(($this->shown)($kind, $id)['is_too_late_to_cancel'])->toBeTrue();
    ($this->act)($kind, $id, 'cancel')->assertConflict()
        ->assertJsonPath('message', 'LHDN allows cancelling only for 72 hours after it found the '.str_replace('-', ' ', $kind).' valid.');

    expect(($this->asked)('/documents/state'))->toBe(0)->and(($this->shown)($kind, $id)['status'])->toBe('valid');
})->with('both kinds');

test('after an unclear answer a check finds out whether the note is cancelled', function (string $kind) {
    $id = ($this->issueAndFinish)($kind);
    $this->cancelAnswer = fn () => Http::failedConnection();
    $this->result = fn () => Http::response('', 500);
    ($this->act)($kind, $id, 'cancel')->assertStatus(502)
        ->assertJsonPath('message', 'LHDN gave no clear answer, so the '.str_replace('-', ' ', $kind).' may be cancelled there. Check with LHDN in a few minutes.');
    expect(($this->shown)($kind, $id))->toMatchArray(['status' => 'valid', 'cancel_requested_at' => '2026-12-27T02:00:05.000000Z']);

    $this->result = fn () => Http::response(['overallStatus' => 'Valid', 'documentSummary' => [
        ['uuid' => 'NOTE1', 'status' => 'Cancelled', 'cancelDateTime' => '2026-12-27T02:00:01Z', 'documentStatusReason' => 'Entered by mistake'],
    ]]);
    ($this->act)($kind, $id, 'check')->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(($this->stock)())->toBe('5.0000');
})->with('both kinds');

test('LHDN is not asked to cancel a credit note whose returned goods are gone', function () {
    $id = ($this->issueAndFinish)('credit-note');
    ($this->moveStock)(StockReason::Damage, '6');

    ($this->act)('credit-note', $id, 'cancel')->assertConflict()->assertJsonPath('reason', 'not_enough_stock');

    expect(($this->asked)('/documents/state'))->toBe(0)->and(($this->shown)('credit-note', $id)['status'])->toBe('valid');
});

test('a credit note that was cancelled on the website of LHDN is cancelled here too, even when its goods are gone', function () {
    $id = ($this->issueAndFinish)('credit-note');
    ($this->moveStock)(StockReason::Damage, '6');
    $this->result = fn () => Http::response(['overallStatus' => 'Valid', 'documentSummary' => [['uuid' => 'NOTE1', 'status' => 'Cancelled']]]);

    ($this->act)('credit-note', $id, 'check')->assertOk()->assertJsonPath('data.status', 'cancelled');

    // Below zero, which shows that the count is wrong. LHDN has decided, so refusing would leave the two apart for good.
    expect(($this->stock)())->toBe('-1.0000');
});

test('LHDN is not asked to cancel a debit note that is part of the price of a credit note', function () {
    $debit = ($this->issueAndFinish)('debit-note');
    ($this->issue)('credit-note', 'note-2')->assertCreated();

    ($this->act)('debit-note', $debit, 'cancel')->assertConflict()
        ->assertJsonPath('message', 'This debit note cannot be cancelled, because its amount is part of the price in CN-000001. Cancel CN-000001 first, and then try again.');

    expect(($this->asked)('/documents/state'))->toBe(0)->and(($this->shown)('debit-note', $debit)['status'])->toBe('valid');
});

test('while it is unclear whether a debit note is cancelled, nothing can be built on its amount', function () {
    $first = ($this->issueAndFinish)('debit-note');
    $second = ($this->issue)('debit-note', 'note-2')->json('data.id');
    DB::table('sales_documents')->where('id', $second)->update(['status' => 'rejected']);
    $this->cancelAnswer = fn () => Http::failedConnection();
    $this->result = fn () => Http::response('', 500);
    ($this->act)('debit-note', $first, 'cancel')->assertStatus(502);
    $message = 'LHDN was asked to cancel DN-000001, and it is not clear yet whether it did. Open DN-000001 and check with LHDN first, and then try again.';

    ($this->issue)('credit-note', 'note-3')->assertConflict()->assertJsonPath('message', $message);
    ($this->act)('debit-note', $second, 'cancel')->assertConflict()->assertJsonPath('message', $message);

    // LHDN still says valid, and the request is old.
    $this->travel(5)->minutes();
    $this->result = fn () => Http::response(['overallStatus' => 'Valid', 'documentSummary' => [['uuid' => 'NOTE1', 'status' => 'Valid']]]);
    ($this->act)('debit-note', $first, 'check')->assertOk()->assertJsonPath('data.cancel_requested_at', null);
    ($this->issue)('credit-note', 'note-3')->assertCreated();
});

test('T-25: a note is only sent, checked and cancelled as what it is, and by its own company', function (string $kind) {
    $id = ($this->issue)($kind)->json('data.id');
    $other = Company::factory()->create(COMPANY_DETAILS);
    $this->user->companies()->attach($other, ['role' => CompanyRole::Owner]);
    $wrongKind = $kind === 'credit-note' ? 'debit-notes' : 'credit-notes';

    foreach (['send', 'check', 'cancel'] as $action) {
        foreach (["/api/companies/{$other->id}/{$kind}s", "{$this->base}/{$wrongKind}", "{$this->base}/invoices"] as $base) {
            $this->postJson("{$base}/{$id}/{$action}", ['reason' => 'x'])->assertNotFound();
        }
    }
    // Nor does a job of another company, which is connected too.
    currentCompany()->runFor($other, fn () => MyInvoisConnection::factory()->create());
    $job = (new SubmitInvoice($other->id, $id))->withFakeQueueInteractions();
    expect(fn () => app()->call([$job, 'handle']))->toThrow(ModelNotFoundException::class);
    expect(($this->asked)('/documentsubmissions/'))->toBe(0)
        ->and(SalesDocument::query()->withoutGlobalScopes()->findOrFail($id)->status->value)->toBe('queued');
})->with('both kinds');
