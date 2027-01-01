<?php

use App\Actions\CancelDocument;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\MyInvoisSubmission;
use App\Models\SalesDocument;
use App\Models\User;
use App\MyInvois\CannotCancelException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mime\Email;

uses(RefreshDatabase::class);

const CHECK_CANCELLATIONS = 'myinvois:check-cancellations';

const STATUS_URL = 'https://api.myinvois.test/api/v1.0/documentsubmissions/';

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER, 'app.url' => 'http://app.test:8080']);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    // Whoever uses the app in these tests, and so asks to cancel.
    $this->requester = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->requester->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->connection = currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());

    // What LHDN says about each document. A test may replace it at any time.
    $this->login = fn () => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]);
    $this->cancelAnswer = fn () => Http::failedConnection();
    $this->status = fn (string $uuid) => Http::failedConnection();
    Http::fake([
        '*/connect/token' => fn () => ($this->login)(),
        '*/documents/state/*' => fn () => ($this->cancelAnswer)(),
        STATUS_URL.'*' => fn (Request $request) => ($this->status)('DOC-'.basename((string) parse_url($request->url(), PHP_URL_PATH))),
    ]);
    $this->says = fn (string $status, array $more = []): Closure => fn (string $uuid) => Http::response([
        'overallStatus' => 'Valid', 'documentSummary' => [['uuid' => $uuid, 'status' => $status, ...$more]],
    ]);

    // LHDN finds each document valid at this moment, so it can be cancelled until 30 December, 02:00.
    $this->lastUid = 0;
    $this->validInvoice = fn (?Company $company = null): SalesDocument => validIn($company ?? $this->company, [
        'submission_uid' => $uid = 'S'.++$this->lastUid, 'document_uuid' => "DOC-{$uid}", 'validated_at' => now(),
    ]);
    $this->makeValid = function (SalesDocument $note): SalesDocument {
        $uid = 'S'.++$this->lastUid;
        DB::table('sales_documents')->where('id', $note->id)->update(['status' => 'valid']);
        currentCompany()->runFor($this->company, fn () => (new MyInvoisSubmission)->forceFill([
            'sales_document_id' => $note->id, 'status' => 'accepted', 'issued_at' => now(), 'answered_at' => now(),
            'submission_uid' => $uid, 'document_uuid' => "DOC-{$uid}", 'validated_at' => now(),
        ])->save());

        return $note;
    };
    $this->make = fn (string $kind): SalesDocument => match ($kind) {
        'invoice' => ($this->validInvoice)(),
        'credit note' => ($this->makeValid)(creditNoteOf(($this->validInvoice)())),
        'debit note' => ($this->makeValid)(debitNoteOf(($this->validInvoice)())),
    };
    $this->url = fn (SalesDocument $document): string => "/api/companies/{$document->company_id}/{$document->type->folder()}/{$document->id}";
    $this->cancel = fn (SalesDocument $document) => $this->postJson(($this->url)($document).'/cancel', ['reason' => 'Wrong buyer']);
    // Asks LHDN to cancel it, and the answer gets lost.
    $this->loseAnswer = function (SalesDocument $document): SalesDocument {
        ($this->cancel)($document)->assertStatus(502);

        return $document;
    };
    $this->unclear = fn (string $kind = 'invoice'): SalesDocument => ($this->loseAnswer)(($this->make)($kind));

    // The same, but somebody else than the user of these tests asks.
    $this->colleague = User::factory()->create();
    $this->colleague->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->loseAnswerOfColleague = function (SalesDocument $document): SalesDocument {
        currentCompany()->runFor($this->company, fn () => expect(fn () => app(CancelDocument::class)->handle($document->fresh(), 'Wrong buyer', $this->colleague))
            ->toThrow(CannotCancelException::class));

        return $document;
    };
    $this->check = fn (SalesDocument $document) => $this->postJson(($this->url)($document).'/check')->assertOk();
    $this->warn = function (): void {
        $this->travelTo('2026-12-29 14:00:00');
        ($this->run)();
        expect(($this->subjects)())->toHaveCount(1)->and(($this->subjects)()[0])->toEndWith('Cancellation still unclear');
    };
    $this->issuerOf = function (SalesDocument $document): User {
        $issuer = User::query()->findOrFail(DB::table('audit_logs')->where('action', 'issued')->where('subject_id', $document->id)->value('user_id'));
        $issuer->companies()->attach($this->company, ['role' => CompanyRole::Owner]);

        return $issuer;
    };

    $this->run = fn () => $this->artisan(CHECK_CANCELLATIONS)->assertSuccessful();
    // The scheduler, minute by minute.
    $this->runFor = function (int $minutes): void {
        for ($minute = 0; $minute < $minutes; $minute++) {
            $this->travel(1)->minutes();
            ($this->run)();
        }
    };
    $this->row = fn (SalesDocument $document): stdClass => DB::table('sales_documents')->where('id', $document->id)->sole();
    $this->shown = fn (SalesDocument $document): array => $this->getJson(($this->url)($document))->assertOk()->json('data');
    $this->checks = fn (): int => Http::recorded(fn (Request $request): bool => str_starts_with($request->url(), STATUS_URL))->count();
    $this->cancels = fn (): int => Http::recorded(fn (Request $request): bool => $request->method() === 'PUT')->count();
    $this->actions = fn (SalesDocument $document): array => DB::table('audit_logs')->where('subject_id', $document->id)
        ->where('action', 'like', '%cancel%')->orderBy('created_at')->orderBy('id')->pluck('action')->all();
    /** @return list<Email> */
    $this->emails = fn (): array => app('mailer')->getSymfonyTransport()->messages()
        ->map(fn ($sent): Email => $sent->getOriginalMessage())->values()->all();
    $this->receivers = fn (): array => array_map(fn (Email $email): string => $email->getTo()[0]->getAddress(), ($this->emails)());
    $this->subjects = fn (): array => array_map(fn (Email $email): string => (string) $email->getSubject(), ($this->emails)());
});

dataset('all kinds', ['invoice', 'credit note', 'debit note']);

test('a cancellation that LHDN did is finished without a click', function (string $kind) {
    $document = ($this->unclear)($kind);
    $this->status = ($this->says)('Cancelled', ['cancelDateTime' => '2026-12-27T02:00:01Z', 'documentStatusReason' => 'Wrong buyer']);

    ($this->runFor)(2);

    expect(($this->row)($document))->toMatchObject([
        'status' => 'cancelled', 'cancelled_at' => '2026-12-27 02:00:01', 'cancel_requested_at' => null, 'cancel_reason' => 'Wrong buyer',
    ])
        ->and(($this->actions)($document))->toBe(['cancel_requested', 'cancelled'])
        // The app never asks to cancel by itself.
        ->and(($this->cancels)())->toBe(1)
        ->and(($this->emails)())->toBe([])
        ->and(($this->shown)($document)['cancel_outcome'])->toBeNull();
})->with('all kinds');

test('a document that is still valid can be cancelled again, and the person who asked is told', function (string $kind) {
    $document = ($this->unclear)($kind);
    $this->status = ($this->says)('Valid');

    ($this->runFor)(2);

    expect(($this->row)($document))->toMatchObject(['status' => 'valid', 'cancel_requested_at' => null, 'cancel_reason' => null])
        ->and(($this->actions)($document))->toBe(['cancel_requested', 'not_cancelled'])
        ->and(($this->cancels)())->toBe(1)
        ->and(($this->receivers)())->toBe([$this->requester->email])
        ->and(($this->shown)($document)['cancel_outcome'])->toBe(['type' => 'not_cancelled', 'at' => '2026-12-27T02:02:00.000000Z']);
    $number = ($this->row)($document)->number;
    $email = ($this->emails)()[0];
    expect($email->getSubject())->toBe(ucfirst($kind)." {$number}: Not cancelled")
        ->and($email->getTextBody())->toContain(
            "LHDN did not cancel this {$kind}, so it is still valid.", 'cancel it again before 30 Dec 2026, 10:00 am (Malaysian time)',
            "http://app.test:8080/companies/{$this->company->id}/{$document->type->folder()}/{$document->id}",
        )
        ->not->toContain('Wrong buyer', 'Kedai Maju');

    $this->cancelAnswer = fn () => Http::response(['status' => 'Cancelled']);
    ($this->cancel)($document)->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancel_outcome', null);
})->with('all kinds');

test('the history of an invoice says that it was not cancelled', function () {
    $invoice = ($this->unclear)();
    $this->status = ($this->says)('Valid');
    ($this->runFor)(2);

    expect(array_slice(($this->shown)($invoice)['timeline'], -2))->toBe([
        ['type' => 'cancel_requested', 'at' => '2026-12-27T02:00:00.000000Z', 'by' => $this->requester->name],
        ['type' => 'not_cancelled', 'at' => '2026-12-27T02:02:00.000000Z', 'by' => null],
    ]);

    // One line is enough once it is cancelled.
    $this->cancelAnswer = fn () => Http::response(['status' => 'Cancelled']);
    ($this->cancel)($invoice)->assertOk();
    expect(array_column(($this->shown)($invoice)['timeline'], 'type'))->not->toContain('cancel_requested', 'not_cancelled');
});

test('after the 72 hours the email says how to undo the document', function (string $kind, string $remedy) {
    $document = ($this->make)($kind);
    $this->travelTo('2026-12-30 01:59:00');
    ($this->loseAnswer)($document);
    $this->status = ($this->says)('Valid');

    ($this->runFor)(2);

    expect(($this->emails)())->toHaveCount(1)
        ->and(($this->emails)()[0]->getTextBody())->toContain("LHDN allowed cancelling until 30 Dec 2026, 10:00 am (Malaysian time), so {$remedy}")
        ->not->toContain('cancel it again');
})->with([
    ['invoice', 'this invoice now needs a credit note instead.'],
    ['credit note', 'it can no longer be cancelled. To reverse it, issue a debit note for the same amount against the original invoice, INV-000001.'],
    ['debit note', 'it can no longer be cancelled. To reverse it, issue a credit note for the same amount against the original invoice, INV-000001.'],
]);

test('LHDN is asked only 2 minutes after the request, because it may still be busy with it', function () {
    ($this->unclear)();
    $before = ($this->checks)();

    $this->travel(119)->seconds();
    ($this->run)();
    expect(($this->checks)())->toBe($before);

    $this->travel(1)->seconds();
    ($this->run)();
    expect(($this->checks)())->toBe($before + 1);
});

test('without an answer the request stays, and the app waits longer each time, but never more than an hour', function () {
    $invoice = ($this->unclear)();
    $minutes = [];
    for ($minute = 1; $minute <= 200; $minute++) {
        $before = ($this->checks)();
        ($this->runFor)(1);
        if (($this->checks)() > $before) {
            $minutes[] = $minute;
        }
    }

    expect($minutes)->toBe([2, 4, 8, 16, 32, 64, 124, 184])
        ->and(($this->row)($invoice))->toMatchObject(['status' => 'valid', 'cancel_requested_at' => '2026-12-27 02:00:00', 'cancel_reason' => 'Wrong buyer'])
        ->and(($this->emails)())->toBe([])
        ->and(($this->cancels)())->toBe(1);
});

test('the app waits as long as LHDN asks when it is busy, also while logging in', function (bool $duringLogin) {
    ($this->unclear)();
    $busy = fn () => Http::response('', 429, ['Retry-After' => '1800']);
    if ($duringLogin) {
        Cache::store(config('myinvois.token_store'))->flush();
        $this->login = $busy;
    } else {
        $this->status = $busy;
    }
    ($this->runFor)(2);
    $calls = Http::recorded()->count();

    ($this->runFor)(29);
    expect(Http::recorded()->count())->toBe($calls);

    ($this->runFor)(1);
    expect(Http::recorded()->count())->toBe($calls + 1);
})->with(['status check' => false, 'login' => true]);

test('one run asks LHDN about at most 5 documents of a company, and the next run goes on with the others', function () {
    $invoices = [];
    for ($i = 0; $i < 7; $i++) {
        $invoices[] = ($this->unclear)();
    }
    $before = ($this->checks)();
    $this->status = ($this->says)('Cancelled');
    $this->travel(2)->minutes();

    ($this->run)();
    expect(($this->checks)())->toBe($before + 5);
    ($this->run)();
    expect(($this->checks)())->toBe($before + 7)
        ->and(DB::table('sales_documents')->whereIn('id', array_column($invoices, 'id'))->where('status', 'cancelled')->count())->toBe(7);
});

test('when LHDN gives no answer, the run leaves the other documents for the next one', function (Closure $answer) {
    ($this->unclear)();
    $second = ($this->unclear)();
    $before = ($this->checks)();
    $this->status = fn (string $uuid) => $uuid === 'DOC-S1' ? $answer() : ($this->says)('Cancelled')($uuid);
    $this->travel(2)->minutes();

    ($this->run)();
    expect(($this->checks)())->toBe($before + 1);

    // A document that never gets an answer does not hold up the others.
    ($this->run)();
    expect(($this->row)($second)->status)->toBe('cancelled');
})->with([
    'no connection' => [fn () => Http::failedConnection()],
    'an error' => [fn () => Http::response('', 500)],
    'busy' => [fn () => Http::response('', 429)],
    'a refused token' => [fn () => Http::response('', 401)],
]);

test('while LHDN cannot be asked the request stays, and it is settled later', function (Closure $breaks, Closure $repairs) {
    $invoice = ($this->unclear)();
    Cache::store(config('myinvois.token_store'))->flush();
    $breaks->call($this);
    ($this->runFor)(2);
    expect(($this->row)($invoice))->toMatchObject(['status' => 'valid', 'cancel_requested_at' => '2026-12-27 02:00:00']);

    $repairs->call($this);
    $this->status = ($this->says)('Cancelled');
    ($this->runFor)(2);
    expect(($this->row)($invoice)->status)->toBe('cancelled');
})->with([
    'login refused' => [
        function () {
            $this->login = fn () => Http::response(['error' => 'invalid_client'], 400);
        },
        function () {
            $this->login = fn () => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]);
        },
    ],
    'not connected' => [
        fn () => currentCompany()->runFor($this->company, fn () => MyInvoisConnection::query()->delete()),
        fn () => currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create()),
    ],
]);

test('while Redis is down the request stays and the command does not fail, and it is settled once Redis is back', function () {
    $invoice = ($this->unclear)();
    config(['myinvois.token_store' => 'redis', 'database.redis.default.port' => 1, 'database.redis.cache.port' => 1]);
    app()->forgetInstance('redis');
    Exceptions::fake();

    ($this->runFor)(2);

    Exceptions::assertReported(RedisException::class);
    expect(($this->row)($invoice))->toMatchObject(['status' => 'valid', 'cancel_requested_at' => '2026-12-27 02:00:00']);

    config(['myinvois.token_store' => 'array']);
    $this->status = ($this->says)('Cancelled');
    ($this->runFor)(2);
    expect(($this->row)($invoice)->status)->toBe('cancelled');
});

test('a mistake with one document does not hold up the others, and the next check tries again', function () {
    $first = ($this->unclear)();
    $second = ($this->unclear)();
    $crash = true;
    SalesDocument::updating(function (SalesDocument $document) use (&$crash, $first): void {
        if ($crash && $document->id === $first->id) {
            throw new RuntimeException('Crash');
        }
    });
    Exceptions::fake();
    $this->status = ($this->says)('Cancelled');

    ($this->runFor)(2);
    Exceptions::assertReported(RuntimeException::class);
    expect(($this->row)($first)->status)->toBe('valid')->and(($this->row)($second)->status)->toBe('cancelled');

    $crash = false;
    ($this->runFor)(2);
    expect(($this->row)($first)->status)->toBe('cancelled');
});

test('a second run during a check does not ask LHDN again', function () {
    $invoice = ($this->unclear)();
    $before = ($this->checks)();
    $runs = 0;
    $this->status = function (string $uuid) use (&$runs) {
        // The next minute starts while LHDN has not answered yet.
        if (++$runs === 1) {
            $this->artisan(CHECK_CANCELLATIONS)->assertSuccessful();
        }

        return ($this->says)('Cancelled')($uuid);
    };

    ($this->runFor)(2);

    expect($runs)->toBe(1)->and(($this->checks)())->toBe($before + 1)
        ->and(($this->actions)($invoice))->toBe(['cancel_requested', 'cancelled']);
});

test('a request that comes during a check is not cleared by its answer, and is checked after 2 minutes of its own', function () {
    $invoice = ($this->unclear)();
    ($this->runFor)(64);
    $isAsking = true;
    $this->status = function (string $uuid) use (&$isAsking, $invoice) {
        if ($isAsking) {
            $isAsking = false;
            $answer = ($this->says)('Valid')($uuid);
            $this->status = fn () => Http::failedConnection();
            // Not as a request, because one in the same process would end the company of the command.
            expect(fn () => app(CancelDocument::class)->handle($invoice->fresh(), 'Wrong buyer', $this->requester))->toThrow(CannotCancelException::class);

            return $answer;
        }

        return Http::failedConnection();
    };
    ($this->runFor)(60);

    expect(($this->row)($invoice))->toMatchObject(['status' => 'valid', 'cancel_requested_at' => '2026-12-27 04:04:00'])
        ->and(($this->emails)())->toBe([]);

    $this->status = ($this->says)('Cancelled');
    ($this->runFor)(2);
    expect(($this->row)($invoice)->status)->toBe('cancelled');
});

test('only documents that LHDN was asked to cancel are checked', function () {
    $invoice = ($this->validInvoice)();
    $cancelled = ($this->validInvoice)();
    $this->cancelAnswer = fn () => Http::response(['status' => 'Cancelled']);
    ($this->cancel)($cancelled)->assertOk();
    $calls = Http::recorded()->count();

    ($this->runFor)(5);

    expect(Http::recorded()->count())->toBe($calls)->and(($this->row)($invoice)->status)->toBe('valid');
});

test('12 hours before the deadline one email says that there is still no answer', function () {
    $invoice = ($this->unclear)();

    $this->travelTo('2026-12-29 13:59:00');
    ($this->run)();
    expect(($this->emails)())->toBe([]);

    ($this->runFor)(1);
    expect(($this->receivers)())->toBe([$this->requester->email])
        ->and(($this->subjects)())->toBe(["Invoice {$invoice->number}: Cancellation still unclear"])
        ->and(($this->emails)()[0]->getTextBody())->toContain(
            'LHDN was asked to cancel this invoice, but has given no clear answer yet.', 'LHDN allows cancelling until 30 Dec 2026, 10:00 am (Malaysian time)',
        );

    ($this->runFor)(30);
    expect(($this->emails)())->toHaveCount(1)
        ->and(($this->row)($invoice)->cancel_requested_at)->toBe('2026-12-27 02:00:00');
});

test('with less than 12 hours left the email goes out after the first check without an answer', function () {
    $invoice = ($this->validInvoice)();
    $this->travelTo('2026-12-29 20:00:00');
    ($this->loseAnswer)($invoice);

    ($this->runFor)(1);
    expect(($this->emails)())->toBe([]);
    ($this->runFor)(1);
    expect(($this->subjects)())->toBe(["Invoice {$invoice->number}: Cancellation still unclear"]);
});

test('no warning is sent when the first check finds the answer', function () {
    $invoice = ($this->validInvoice)();
    $this->travelTo('2026-12-29 20:00:00');
    ($this->loseAnswer)($invoice);
    $this->status = ($this->says)('Cancelled');

    ($this->runFor)(2);

    expect(($this->row)($invoice)->status)->toBe('cancelled')->and(($this->emails)())->toBe([]);
});

test('a day after the deadline the app stops checking and says so once, and checking by hand still works', function () {
    $invoice = ($this->unclear)();
    $this->travelTo('2026-12-31 01:00:00');
    ($this->run)();
    expect(($this->actions)($invoice))->toBe(['cancel_requested']);

    $this->travelTo('2026-12-31 02:00:00');
    ($this->run)();
    $checks = ($this->checks)();
    ($this->runFor)(5);
    $this->travel(1)->days();
    ($this->run)();

    expect(($this->checks)())->toBe($checks)
        ->and(($this->actions)($invoice))->toBe(['cancel_requested', 'cancel_check_stopped'])
        ->and(($this->subjects)())->toBe([
            "Invoice {$invoice->number}: Cancellation still unclear", "Invoice {$invoice->number}: Cancellation never confirmed",
        ])
        ->and(($this->emails)()[1]->getTextBody())->toContain('The app no longer checks by itself', 'Check with LHDN', 'this invoice needs a credit note instead')
        ->and(($this->shown)($invoice)['cancel_outcome'])->toBe(['type' => 'cancel_check_stopped', 'at' => '2026-12-31T02:00:00.000000Z'])
        ->and(array_column(($this->shown)($invoice)['timeline'], 'type'))->toContain('cancel_check_stopped')
        // LHDN may have cancelled it, so it still blocks payments and notes.
        ->and(($this->row)($invoice)->cancel_requested_at)->toBe('2026-12-27 02:00:00');

    $this->status = ($this->says)('Cancelled');
    $this->postJson(($this->url)($invoice).'/check')->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancel_outcome', null);
});

test('after the computer was off for a week, LHDN is asked once more before the app stops', function (string $status, string $expected) {
    $invoice = ($this->unclear)();
    $this->status = ($this->says)($status);
    $this->travel(7)->days();

    ($this->run)();

    expect(($this->actions)($invoice))->toBe(['cancel_requested', $expected]);
})->with([['Cancelled', 'cancelled'], ['Valid', 'not_cancelled'], ['Unheard of', 'cancel_check_stopped']]);

test('when it is not known when LHDN found it valid, the warning comes at once and the app stops 4 days after the request', function () {
    $invoice = ($this->unclear)();
    DB::table('myinvois_submissions')->update(['validated_at' => null]);

    ($this->runFor)(2);
    expect(($this->emails)()[0]->getTextBody())->toContain('LHDN allows cancelling only for 72 hours after it found the invoice valid');

    $this->travelTo('2026-12-31 01:59:59');
    ($this->run)();
    expect(($this->actions)($invoice))->toBe(['cancel_requested']);
    $this->travel(1)->hours();
    ($this->run)();
    expect(($this->actions)($invoice))->toBe(['cancel_requested', 'cancel_check_stopped']);
});

test('somebody who left the company gets no email, and the person who issued the document gets it instead', function (string $kind) {
    $document = ($this->unclear)($kind);
    $issuer = ($this->issuerOf)($document);
    $this->requester->companies()->detach($this->company);
    $this->status = ($this->says)('Valid');

    ($this->runFor)(2);

    expect(($this->receivers)())->toBe([$issuer->email]);
})->with('all kinds');

test('when both have left nobody gets an email, and the page still shows the result', function (string $kind) {
    $document = ($this->unclear)($kind);
    $this->requester->companies()->detach($this->company);
    $this->status = ($this->says)('Valid');

    ($this->runFor)(2);
    $this->requester->companies()->attach($this->company, ['role' => CompanyRole::Owner]);

    expect(($this->emails)())->toBe([])->and(DB::table('invoice_notifications')->count())->toBe(0)
        ->and(($this->shown)($document)['cancel_outcome']['type'])->toBe('not_cancelled');
})->with('all kinds');

test('running the check many times sends one email for each request and outcome', function () {
    $invoice = ($this->unclear)();
    $this->travelTo('2026-12-29 14:00:00');
    ($this->runFor)(70);
    expect(($this->emails)())->toHaveCount(1);

    $this->status = ($this->says)('Valid');
    ($this->runFor)(70);
    expect(($this->subjects)())->toBe(["Invoice {$invoice->number}: Cancellation still unclear", "Invoice {$invoice->number}: Not cancelled"]);

    // A new request is a new reason to write.
    $this->status = fn () => Http::failedConnection();
    ($this->loseAnswer)($invoice);
    $this->status = ($this->says)('Valid');
    ($this->runFor)(70);
    expect(array_count_values(($this->subjects)()))->toBe([
        "Invoice {$invoice->number}: Cancellation still unclear" => 1, "Invoice {$invoice->number}: Not cancelled" => 2,
    ]);
});

test('when a colleague checks by hand and it is still valid, the person who asked to cancel gets one email', function (string $kind) {
    $document = ($this->loseAnswerOfColleague)(($this->make)($kind));
    $this->status = ($this->says)('Valid');
    $this->travel(2)->minutes();

    ($this->check)($document)->assertJsonPath('data.cancel_outcome.type', 'not_cancelled');
    ($this->check)($document)->assertJsonPath('data.cancel_outcome.type', 'not_cancelled');
    ($this->run)();

    expect(($this->actions)($document))->toBe(['cancel_requested', 'not_cancelled'])
        ->and(($this->receivers)())->toBe([$this->colleague->email])
        ->and(($this->subjects)()[0])->toEndWith('Not cancelled');
})->with('all kinds');

test('whoever checks by hand gets no email about what the page shows them', function (string $kind) {
    $document = ($this->unclear)($kind);
    $this->status = ($this->says)('Valid');
    $this->travel(2)->minutes();

    ($this->check)($document)->assertJsonPath('data.cancel_outcome.type', 'not_cancelled');
    ($this->runFor)(5);

    expect(($this->actions)($document))->toBe(['cancel_requested', 'not_cancelled'])->and(($this->emails)())->toBe([]);
})->with('all kinds');

test('the person who issued it gets no email either when they check by hand for somebody who left', function () {
    $invoice = ($this->loseAnswerOfColleague)(($this->validInvoice)());
    DB::table('audit_logs')->where('action', 'issued')->where('subject_id', $invoice->id)->update(['user_id' => $this->requester->id]);
    $this->colleague->companies()->detach($this->company);
    $this->status = ($this->says)('Valid');
    $this->travel(2)->minutes();

    ($this->check)($invoice)->assertJsonPath('data.cancel_outcome.type', 'not_cancelled');

    expect(($this->emails)())->toBe([]);
});

test('whoever was told that it is unclear is told once when it is cancelled after all', function (string $kind, string $advice) {
    $document = ($this->unclear)($kind);
    ($this->warn)();
    $this->status = ($this->says)('Cancelled');

    ($this->runFor)(70);

    $number = ($this->row)($document)->number;
    expect(($this->row)($document)->status)->toBe('cancelled')
        ->and(($this->receivers)())->toBe([$this->requester->email, $this->requester->email])
        ->and(($this->subjects)()[1])->toBe(ucfirst($kind)." {$number}: Cancelled")
        ->and(($this->emails)()[1]->getTextBody())->toContain("LHDN has now confirmed that this {$kind} is cancelled. {$advice}")
        ->not->toContain('Wrong buyer', 'Kedai Maju');
})->with([
    ['invoice', 'You do not need to do anything else. Do not issue a credit note for it.'],
    ['credit note', 'You do not need to do anything else. Do not issue a debit note to reverse it.'],
    ['debit note', 'You do not need to do anything else. Do not issue a credit note to reverse it.'],
]);

test('after the app stopped, a check by a colleague that finds it cancelled sends one email', function () {
    $invoice = ($this->loseAnswerOfColleague)(($this->validInvoice)());
    ($this->warn)();
    $this->travelTo('2026-12-31 02:00:00');
    ($this->run)();
    $this->status = ($this->says)('Cancelled');

    ($this->check)($invoice)->assertJsonPath('data.status', 'cancelled');
    ($this->check)($invoice);
    ($this->run)();

    expect(array_map(fn (string $subject): string => str($subject)->after(': ')->value(), ($this->subjects)()))
        ->toBe(['Cancellation still unclear', 'Cancellation never confirmed', 'Cancelled'])
        ->and(array_unique(($this->receivers)()))->toBe([$this->colleague->email]);
});

test('whoever finds out by hand that it is cancelled gets no email about it', function () {
    $invoice = ($this->unclear)();
    ($this->warn)();
    $this->status = ($this->says)('Cancelled');

    ($this->check)($invoice)->assertJsonPath('data.status', 'cancelled');

    expect(($this->emails)())->toHaveCount(1);
});

test('when somebody else cancels it again, the person who was told that it is unclear hears about it', function () {
    $invoice = ($this->loseAnswerOfColleague)(($this->validInvoice)());
    ($this->warn)();
    $this->cancelAnswer = fn () => Http::response(['status' => 'Cancelled']);

    ($this->cancel)($invoice)->assertOk()->assertJsonPath('data.status', 'cancelled');

    expect(($this->receivers)())->toBe([$this->colleague->email, $this->colleague->email])
        ->and(($this->subjects)()[1])->toEndWith(': Cancelled');
});

test('nobody hears that it is cancelled after they left, or after they heard that it was not', function (string $why) {
    $invoice = ($this->unclear)();
    ($this->warn)();
    if ($why === 'left') {
        ($this->issuerOf)($invoice);
        $this->requester->companies()->detach($this->company);
    } else {
        $this->status = ($this->says)('Valid');
        ($this->runFor)(60);
        $this->status = fn () => Http::failedConnection();
        currentCompany()->runFor($this->company, fn () => expect(fn () => app(CancelDocument::class)->handle($invoice->fresh(), 'Again', $this->colleague))
            ->toThrow(CannotCancelException::class));
    }
    $before = count(($this->emails)());
    $this->status = ($this->says)('Cancelled');
    ($this->runFor)(60);

    expect(($this->row)($invoice)->status)->toBe('cancelled')->and(($this->emails)())->toHaveCount($before);
})->with(['left', 'heard that it was not']);

test('an email that could not be sent before it was cancelled is not sent any more, and neither is another one', function () {
    $invoice = ($this->unclear)();
    $transport = config('mail.default');
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
    Exceptions::fake();
    $this->travelTo('2026-12-29 14:00:00');
    ($this->run)();
    config(['mail.default' => $transport]);
    expect(DB::table('invoice_notifications')->sole())->toMatchObject(['result' => 'cancel_unclear', 'sent_at' => null]);
    $this->status = ($this->says)('Cancelled');

    ($this->runFor)(70);
    $this->artisan('invoices:send-missed-notifications')->assertSuccessful();

    expect(($this->row)($invoice)->status)->toBe('cancelled')->and(($this->emails)())->toBe([]);
});

test('T-25: each company is checked with its own connection', function () {
    $other = Company::factory()->create(COMPANY_DETAILS);
    $this->requester->companies()->attach($other, ['role' => CompanyRole::Owner]);
    currentCompany()->runFor($other, fn () => MyInvoisConnection::factory()->create(['client_id' => 'other-client']));
    $own = ($this->unclear)();
    $foreign = ($this->loseAnswer)(($this->validInvoice)($other));
    Cache::store(config('myinvois.token_store'))->flush();
    $this->status = ($this->says)('Cancelled');

    ($this->runFor)(2);

    expect(($this->row)($own)->status)->toBe('cancelled')->and(($this->row)($foreign)->status)->toBe('cancelled');
    $clients = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/connect/token'))
        ->map(fn (array $pair): string => $pair[0]['client_id'])->unique()->sort()->values()->all();
    expect($clients)->toBe(collect([$this->connection->client_id, 'other-client'])->sort()->values()->all());
});

test('unclear cancellations are looked for every minute', function () {
    $scheduled = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, CHECK_CANCELLATIONS));

    expect($scheduled?->expression)->toBe('* * * * *');
});
