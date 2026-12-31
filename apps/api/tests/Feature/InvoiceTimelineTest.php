<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\SalesDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL, 'name' => 'Aminah']);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->invoice = issuedIn($this->company);
    $this->url = "/api/companies/{$this->company->id}/invoices/{$this->invoice->id}";

    // Each row is a minute after the one before.
    $this->log = function (string $action, ?User $user = null, ?SalesDocument $invoice = null): void {
        $this->travel(1)->minutes();
        $invoice ??= $this->invoice;
        currentCompany()->runFor(Company::query()->findOrFail($invoice->company_id), fn () => AuditLog::ofDocument($action, $invoice, $user));
    };
    $this->setStatus = fn (string $status) => DB::table('sales_documents')->where('id', $this->invoice->id)->update(['status' => $status, 'cancelled_at' => $status === 'cancelled' ? now() : null]);
    $this->timeline = fn (): array => $this->getJson($this->url)->assertOk()->json('data.timeline');
    $this->types = fn (): array => array_column(($this->timeline)(), 'type');
});

test('shows what happened, oldest first, and who did it when it was a person', function () {
    $issuer = User::query()->findOrFail(DB::table('audit_logs')->where('action', 'issued')->value('user_id'));
    ($this->log)('sent');
    ($this->log)('submitted');
    ($this->log)('valid');

    expect(($this->timeline)())->toBe([
        ['type' => 'issued', 'at' => '2026-12-27T02:00:00.000000Z', 'by' => $issuer->name],
        ['type' => 'sent', 'at' => '2026-12-27T02:01:00.000000Z', 'by' => null, 'attempts' => 1, 'last_at' => '2026-12-27T02:01:00.000000Z'],
        ['type' => 'submitted', 'at' => '2026-12-27T02:02:00.000000Z', 'by' => null],
        ['type' => 'valid', 'at' => '2026-12-27T02:03:00.000000Z', 'by' => null],
    ]);
});

test('shows only the name of a person', function () {
    ($this->log)('send_requested', $this->user);

    $json = json_encode(($this->timeline)());
    expect($json)->toContain('Aminah')->not->toContain($this->user->email)->not->toContain($this->user->id);
});

test('shows each result', function (string $action) {
    ($this->log)($action);

    expect(($this->types)())->toBe(['issued', $action]);
})->with(['invalid', 'rejected', 'needs_reconciliation']);

test('events of the same moment keep the order in which they were written', function () {
    $this->freezeTime();
    foreach (['sent', 'rejected', 'send_requested', 'sent', 'submitted'] as $action) {
        currentCompany()->runFor($this->company, fn () => AuditLog::ofDocument($action, $this->invoice, null));
    }

    expect(($this->types)())->toBe(['issued', 'sent', 'rejected', 'send_requested', 'sent', 'submitted']);
});

test('attempts in a row are one event, while the log keeps each of them', function () {
    foreach (range(1, 12) as $attempt) {
        ($this->log)('sent');
    }

    $timeline = ($this->timeline)();
    expect($timeline)->toHaveCount(2)
        ->and($timeline[1])->toBe([
            'type' => 'sent', 'at' => '2026-12-27T02:01:00.000000Z', 'by' => null, 'attempts' => 12, 'last_at' => '2026-12-27T02:12:00.000000Z',
        ])
        ->and(DB::table('audit_logs')->where('action', 'sent')->count())->toBe(12);
});

test('a refresh gets a few rows from the database, also after a day of attempts', function () {
    ($this->log)('sent');
    $row = (array) DB::table('audit_logs')->where('action', 'sent')->sole();
    DB::table('audit_logs')->insert(array_map(
        fn (int $number): array => [...$row, 'id' => sprintf('01zzzzzzzzzzzzzzzzzzzz%04d', $number)], range(1, 1440),
    ));
    $loaded = 0;
    AuditLog::retrieved(function () use (&$loaded): void {
        $loaded++;
    });

    expect(($this->timeline)()[1]['attempts'])->toBe(1441)->and($loaded)->toBe(2);
});

test('asking to send again shows the person, and starts a new group', function () {
    foreach (['sent', 'sent', 'needs_reconciliation'] as $action) {
        ($this->log)($action);
    }
    ($this->log)('send_requested', $this->user);
    ($this->log)('sent');

    $timeline = ($this->timeline)();
    expect(array_column($timeline, 'type'))->toBe(['issued', 'sent', 'needs_reconciliation', 'send_requested', 'sent'])
        ->and($timeline[3]['by'])->toBe('Aminah')
        ->and(array_column($timeline, 'attempts'))->toBe([2, 1]);
});

test('an invoice from before attempts were logged shows only what is known', function () {
    ($this->log)('submitted');
    ($this->log)('valid');

    expect(($this->types)())->toBe(['issued', 'submitted', 'valid']);
});

test('asking to cancel shows until the invoice is cancelled', function () {
    ($this->log)('valid');
    ($this->log)('cancel_requested', $this->user);
    expect(($this->timeline)()[2])->toMatchArray(['type' => 'cancel_requested', 'by' => 'Aminah']);

    ($this->log)('cancelled', $this->user);
    ($this->setStatus)('cancelled');

    expect(($this->types)())->toBe(['issued', 'valid', 'cancelled'])->and(($this->timeline)()[2]['by'])->toBe('Aminah');
});

test('a request that was not sent shows until the invoice is cancelled', function () {
    ($this->log)('cancel_requested', $this->user);
    ($this->log)('cancel_not_sent');
    ($this->log)('cancel_requested', $this->user);
    expect(($this->types)())->toBe(['issued', 'cancel_requested', 'cancel_not_sent', 'cancel_requested']);

    ($this->log)('cancelled', $this->user);
    ($this->setStatus)('cancelled');

    expect(($this->types)())->toBe(['issued', 'cancelled']);
});

test('an older cancellation that the app finished shows who asked for it last', function () {
    ($this->log)('cancel_requested', User::factory()->create());
    ($this->log)('cancel_requested', $this->user);
    ($this->log)('cancelled');
    ($this->setStatus)('cancelled');

    expect(($this->timeline)()[1])->toMatchArray(['type' => 'cancelled', 'by' => 'Aminah']);
});

test('shows payments and voided payments with their amounts', function () {
    $this->travel(1)->minutes();
    $payment = $this->postJson("{$this->url}/payments", ['amount' => '40.50', 'paid_on' => '2026-12-27', 'method' => '03', 'reference' => null], ['Idempotency-Key' => 'payment-1'])
        ->assertOk()->json('data.payments.0.id');
    $this->travel(1)->minutes();

    $timeline = $this->postJson("{$this->url}/payments/{$payment}/void")->assertOk()->json('data.timeline');

    expect(array_slice($timeline, 1))->toBe([
        ['type' => 'payment_recorded', 'at' => '2026-12-27T02:01:00.000000Z', 'by' => 'Aminah', 'amount' => '40.50'],
        ['type' => 'payment_voided', 'at' => '2026-12-27T02:02:00.000000Z', 'by' => 'Aminah', 'amount' => '40.50'],
    ]);
});

test('shows nothing of another invoice or another company', function () {
    $other = Company::factory()->create(COMPANY_DETAILS);
    $foreign = issuedIn($other);
    $sibling = issuedIn($this->company);
    ($this->log)('valid', null, $foreign);
    ($this->log)('rejected', null, $sibling);
    // Cannot happen in the app, and must stay hidden even so.
    DB::table('audit_logs')->where('subject_id', $foreign->id)->update(['subject_id' => $this->invoice->id]);

    expect(($this->types)())->toBe(['issued']);
});

test('a draft has no timeline', function () {
    $draft = draftIn($this->company);

    $this->getJson("/api/companies/{$this->company->id}/invoices/{$draft->id}")->assertOk()->assertJsonMissingPath('data.timeline');
});
