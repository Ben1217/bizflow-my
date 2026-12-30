<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Jobs\FetchValidationResult;
use App\Jobs\SendInvoiceNotification;
use App\Jobs\SubmitInvoice;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

uses(RefreshDatabase::class);

const MISSED = 'invoices:send-missed-notifications';

const PRIVATE_DETAILS = [
    'C2584563222', '202001234567', '60312345678', 'Syarikat', 'C2584563200', '201901234567', '60123456789', 'Kedai Maju', 'Jalan Besar', 'Wrong buyer', '100.00',
];

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER, 'app.url' => 'http://app.test:8080']);
    // Emails go through the queue like in the app. The other jobs are run by hand.
    Queue::fake([SubmitInvoice::class, FetchValidationResult::class]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->owner = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->owner->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    $this->invoice = issuedIn($this->company);
    $this->issuer = User::query()->findOrFail(DB::table('audit_logs')->where('action', 'issued')->value('user_id'));
    $this->issuer->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->url = "/api/companies/{$this->company->id}/invoices/{$this->invoice->id}";

    // The answers of LHDN, which a test may replace at any time.
    $this->login = fn () => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]);
    $this->submit = fn () => Http::response('', 400);
    $this->search = fn () => Http::response('', 500);
    $this->result = fn () => Http::response(['overallStatus' => 'in progress', 'documentSummary' => []]);
    Http::fake([
        '*/connect/token' => fn () => ($this->login)(),
        '*/documentsubmissions/' => fn () => ($this->submit)(),
        '*/documents/search*' => fn () => ($this->search)(),
        '*/documentsubmissions/SUBMISSION1*' => fn () => ($this->result)(),
        '*/documents/DOCUMENT1/details' => fn () => Http::response(['uuid' => 'DOCUMENT1', 'status' => 'Invalid', 'validationResults' => [
            'validationSteps' => [['status' => 'Invalid', 'error' => ['errorCode' => 'ERR406', 'error' => 'Wrong buyer TIN C2584563200']]],
        ]]),
    ]);
    $this->accept = fn () => Http::response([
        'submissionUid' => 'SUBMISSION1', 'acceptedDocuments' => [['uuid' => 'DOCUMENT1', 'invoiceCodeNumber' => $this->invoice->number]],
    ], 202);
    $this->refuseLogin = fn () => Http::response(['error' => 'invalid_client'], 400);

    $this->run = function (string $class, int $attempt = 1): void {
        $job = (new $class($this->company->id, $this->invoice->id))->withFakeQueueInteractions();
        $job->job->attempts = $attempt;
        app()->call([$job, 'handle']);
    };
    $this->end = fn (string $class, Throwable $why) => (new $class($this->company->id, $this->invoice->id))->failed($why);
    $this->tooLong = new MaxAttemptsExceededException('Too long');
    $this->beSubmitted = function (): void {
        $this->submit = $this->accept;
        ($this->run)(SubmitInvoice::class);
        $this->travel(5)->seconds();
    };
    $this->reject = fn () => ($this->run)(SubmitInvoice::class);

    $this->status = fn (): string => DB::table('sales_documents')->where('id', $this->invoice->id)->value('status');
    $this->rows = fn (): array => DB::table('invoice_notifications')->orderBy('id')->get()->all();
    $this->results = fn (): array => array_column(($this->rows)(), 'result');
    /** @return list<Email> */
    $this->emails = fn (): array => app('mailer')->getSymfonyTransport()->messages()
        ->map(fn ($sent): Email => $sent->getOriginalMessage())->values()->all();
    $this->receivers = fn (): array => array_map(fn (Email $email): string => $email->getTo()[0]->getAddress(), ($this->emails)());
    $this->missed = fn () => $this->artisan(MISSED)->assertSuccessful();
    $this->breakQueue = function (): Closure {
        $working = Queue::getFacadeRoot();
        Queue::shouldReceive('connection')->andThrow(new RuntimeException('Redis is down'));

        return fn () => Queue::swap($working);
    };
    // Every way in which the app stops with an invoice that is not valid.
    $this->stop = fn (string $how) => match ($how) {
        'rejected' => ($this->reject)(),
        'invalid' => [
            ($this->beSubmitted)(),
            $this->result = fn () => Http::response(['overallStatus' => 'invalid', 'documentSummary' => [['uuid' => 'DOCUMENT1', 'status' => 'Invalid']]]),
            ($this->run)(FetchValidationResult::class),
        ],
        'reconciliation' => [
            $this->submit = fn () => Http::failedConnection(),
            ($this->run)(SubmitInvoice::class),
            $this->travel(60)->seconds(),
            ($this->run)(SubmitInvoice::class, 2),
        ],
        'login refused while sending' => [$this->login = $this->refuseLogin, ($this->run)(SubmitInvoice::class)],
        'login refused while checking' => [
            ($this->beSubmitted)(), $this->travel(2)->hours(), $this->login = $this->refuseLogin, ($this->run)(FetchValidationResult::class),
        ],
        'mistake while sending' => [
            $this->login = fn () => Http::response('', 503), ($this->run)(SubmitInvoice::class), $this->travel(60)->seconds(),
            ($this->end)(SubmitInvoice::class, new Error('Oops')),
        ],
        'mistake while checking' => [($this->beSubmitted)(), ($this->end)(FetchValidationResult::class, new Error('Oops'))],
        'a day without LHDN' => [
            $this->login = fn () => Http::response('', 503), ($this->run)(SubmitInvoice::class), $this->travel(1)->days(),
            ($this->end)(SubmitInvoice::class, $this->tooLong),
        ],
        'a day in the queue' => [$this->travel(1)->days(), ($this->end)(SubmitInvoice::class, $this->tooLong)],
        'a day without a result' => [
            ($this->beSubmitted)(), ($this->run)(FetchValidationResult::class), $this->travel(1)->days(),
            ($this->end)(FetchValidationResult::class, $this->tooLong),
        ],
    };
});

dataset('ways to stop', [
    'rejected' => ['rejected', 'rejected', 'Rejected'],
    'invalid' => ['invalid', 'invalid', 'Invalid'],
    'reconciliation' => ['reconciliation', 'needs_reconciliation', 'Reconciliation Required'],
    'login refused while sending' => ['login refused while sending', 'login_refused', 'Login refused'],
    'login refused while checking' => ['login refused while checking', 'login_refused', 'Login refused'],
    'mistake while sending' => ['mistake while sending', 'unexpected', 'Stopped by a mistake in the app'],
    'mistake while checking' => ['mistake while checking', 'unexpected', 'Stopped by a mistake in the app'],
    'a day without LHDN' => ['a day without LHDN', 'timed_out', 'Stopped after a day'],
    'a day in the queue' => ['a day in the queue', 'timed_out', 'Stopped after a day'],
    'a day without a result' => ['a day without a result', 'timed_out', 'Stopped after a day'],
]);

test('T-16: the person who issued the invoice gets one email with its number, status and link', function (string $how, string $result, string $label) {
    ($this->stop)($how);

    expect(($this->results)())->toBe([$result])
        ->and(($this->receivers)())->toBe([$this->issuer->email])
        ->and(($this->rows)()[0])->toMatchObject(['company_id' => $this->company->id, 'sales_document_id' => $this->invoice->id, 'user_id' => $this->issuer->id]);
    $email = ($this->emails)()[0];
    expect($email->getSubject())->toBe("Invoice {$this->invoice->number}: {$label}")
        ->and($email->getTextBody())->toContain($this->invoice->number, "Status: {$label}", "http://app.test:8080/companies/{$this->company->id}/invoices/{$this->invoice->id}")
        ->not->toContain('&#', '&amp;');
})->with('ways to stop');

test('no email, row or job has private details, and only the email has the address', function (string $how) {
    $payloads = [];
    Event::listen(function (JobProcessing $event) use (&$payloads): void {
        $payloads[] = $event->job->getRawBody();
    });

    ($this->stop)($how);

    expect(($this->emails)()[0]->toString())->not->toContain(...PRIVATE_DETAILS)
        ->and($payloads)->toHaveCount(1)
        ->and(implode($payloads).json_encode(($this->rows)()))->not->toContain($this->issuer->email, $this->issuer->name, ...PRIVATE_DETAILS);
})->with('ways to stop');

test('running everything again sends no second email', function (string $how) {
    ($this->stop)($how);
    ($this->stop)($how);
    $row = ($this->rows)()[0];
    app()->call([new SendInvoiceNotification($this->company->id, $row->id), 'handle']);
    $this->travel(2)->hours();
    ($this->missed)();

    expect(($this->rows)())->toHaveCount(1)->and(($this->emails)())->toHaveCount(1);
})->with(['rejected', 'invalid', 'reconciliation', 'login refused while sending', 'mistake while checking', 'a day in the queue']);

test('the email about reconciliation warns against issuing the invoice again', function () {
    ($this->stop)('reconciliation');

    expect(($this->emails)()[0]->getTextBody())
        ->toContain('LHDN may already have it', 'do not issue it again', 'may still be searching');
});

test('T-16: after the last try the problem is shown, and sending by hand works', function () {
    ($this->stop)('a day without LHDN');
    $this->getJson($this->url)->assertOk()
        ->assertJsonPath('data.lhdn.attention', 'timed_out')->assertJsonPath('data.lhdn.problem', 'unavailable')->assertJsonPath('data.lhdn.retry_at', null);

    $this->login = fn () => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]);
    $this->submit = $this->accept;
    $this->postJson("{$this->url}/send")->assertOk()->assertJsonPath('data.status', 'queued')->assertJsonPath('data.lhdn.attention', null);
    ($this->run)(SubmitInvoice::class);

    expect(($this->status)())->toBe('submitted')->and(($this->emails)())->toHaveCount(1);
});

test('a corrected invoice that fails again sends a new email, to the person who corrected it', function () {
    ($this->reject)();
    $this->travel(1)->minutes();
    $this->postJson("{$this->url}/correction", correctionOf($this->invoice), ['Idempotency-Key' => 'key-1'])->assertOk();
    ($this->reject)();

    expect(($this->results)())->toBe(['rejected', 'rejected'])
        ->and(($this->receivers)())->toBe([$this->issuer->email, $this->owner->email]);
});

test('an invoice that is sent again by hand and fails sends a new email, still to the person who issued it', function () {
    ($this->reject)();
    $this->travel(1)->minutes();
    $this->postJson("{$this->url}/send")->assertOk();
    ($this->reject)();

    expect(($this->results)())->toBe(['rejected', 'rejected'])
        ->and(($this->receivers)())->toBe([$this->issuer->email, $this->issuer->email]);
});

test('one attempt can have two different results', function () {
    ($this->stop)('reconciliation');
    $this->travel(1)->days();
    ($this->end)(SubmitInvoice::class, $this->tooLong);

    expect(($this->results)())->toBe(['needs_reconciliation', 'timed_out'])->and(($this->emails)())->toHaveCount(2);
});

test('an old job that ends does not say that the app stopped while a newer one goes on', function () {
    $this->login = fn () => Http::response('', 503);
    ($this->run)(SubmitInvoice::class);
    $this->travel(1)->days();
    $this->postJson("{$this->url}/send")->assertOk();
    ($this->end)(SubmitInvoice::class, $this->tooLong);

    expect(($this->rows)())->toBe([]);
});

test('a valid invoice sends no email', function () {
    ($this->beSubmitted)();
    $this->result = fn () => Http::response(['documentSummary' => [['uuid' => 'DOCUMENT1', 'status' => 'Valid', 'longId' => 'LONG1']]]);
    ($this->run)(FetchValidationResult::class);

    expect(($this->status)())->toBe('valid')->and(($this->rows)())->toBe([])->and(($this->emails)())->toBe([]);
});

test('somebody who no longer belongs to the company gets no email', function (bool $leavesBefore) {
    $leave = fn () => $this->issuer->companies()->detach($this->company);
    if ($leavesBefore) {
        $leave();
        ($this->reject)();
    } else {
        $repair = ($this->breakQueue)();
        ($this->reject)();
        $repair();
        $leave();
        $this->travel(5)->minutes();
        ($this->missed)();
    }

    expect(($this->status)())->toBe('rejected')->and(($this->emails)())->toBe([])->and(($this->rows)())->toHaveCount($leavesBefore ? 0 : 1);
})->with(['before the result' => true, 'before the email' => false]);

test('while the mail server is down the invoice is unaffected, and the email is sent later', function () {
    $logged = '';
    Event::listen(function (MessageLogged $event) use (&$logged): void {
        $logged .= $event->message.print_r(array_map(strval(...), $event->context), true);
    });
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);

    ($this->reject)();

    expect(($this->status)())->toBe('rejected')
        ->and(($this->rows)()[0])->toMatchObject(['sent_at' => null, 'claimed_until' => null])
        ->and($logged)->toContain('could not be sent')->not->toContain($this->issuer->email);
    config(['mail.default' => 'array']);
    app()->call([new SendInvoiceNotification($this->company->id, ($this->rows)()[0]->id), 'handle']);
    expect(($this->receivers)())->toBe([$this->issuer->email])->and(($this->rows)()[0]->sent_at)->not->toBeNull();
});

test('the error of a mail server that repeats the address is not kept', function () {
    Mail::extend('refusing', fn () => new class implements TransportInterface
    {
        public function send($message, $envelope = null): ?SentMessage
        {
            throw new TransportException('550 unknown user <'.$envelope?->getRecipients()[0]->getAddress().$message->getTo()[0]->getAddress().'>');
        }

        public function __toString(): string
        {
            return 'refusing';
        }
    });
    config(['mail.default' => 'refusing', 'mail.mailers.refusing' => ['transport' => 'refusing']]);
    $repair = ($this->breakQueue)();
    ($this->reject)();
    $repair();

    try {
        app()->call([new SendInvoiceNotification($this->company->id, ($this->rows)()[0]->id), 'handle']);
        $this->fail('Nothing was thrown.');
    } catch (RuntimeException $exception) {
        expect((string) $exception)->toContain('could not be sent', 'TransportException')->not->toContain($this->issuer->email);
    }
});

test('while Redis is down the invoice is unaffected, and the command sends the email once', function () {
    $repair = ($this->breakQueue)();
    ($this->reject)();
    expect(($this->status)())->toBe('rejected')->and(($this->rows)()[0])->toMatchObject(['queued_at' => null, 'sent_at' => null]);
    $this->travel(5)->minutes();
    expect(fn () => $this->artisan(MISSED)->run())->toThrow(RuntimeException::class);
    expect(($this->rows)()[0]->queued_at)->toBeNull();

    $repair();
    ($this->missed)();
    ($this->missed)();

    expect(($this->receivers)())->toBe([$this->issuer->email]);
});

test('the command leaves emails alone that are new, on their way, sent or older than a day', function (int $minutesAgo, array $changes, int $sent) {
    $repair = ($this->breakQueue)();
    ($this->reject)();
    $repair();
    DB::table('invoice_notifications')->update(['created_at' => now()->subMinutes($minutesAgo), ...$changes]);

    ($this->missed)();

    expect(($this->emails)())->toHaveCount($sent);
})->with([
    'never queued' => [5, [], 1],
    'new' => [4, [], 0],
    'queued, and perhaps still tried' => [59, ['queued_at' => '2026-12-27 01:01:00'], 0],
    'queued, and lost' => [60, ['queued_at' => '2026-12-27 01:00:00'], 1],
    'sent' => [60, ['queued_at' => '2026-12-27 01:00:00', 'sent_at' => '2026-12-27 01:00:01'], 0],
    'almost a day old' => [1439, [], 1],
    'a day old' => [1440, [], 0],
]);

test('an email that waited in the queue for a day is no longer sent', function () {
    $repair = ($this->breakQueue)();
    ($this->reject)();
    $repair();
    $this->travel(1)->days();

    app()->call([new SendInvoiceNotification($this->company->id, ($this->rows)()[0]->id), 'handle']);

    expect(($this->emails)())->toBe([]);
});

test('an invoice from before the emails existed causes none by itself', function () {
    DB::table('sales_documents')->update(['queued_at' => null]);

    $this->artisan('myinvois:resume-lost-jobs')->assertSuccessful();
    ($this->missed)();
    $this->getJson($this->url)->assertOk()->assertJsonPath('data.lhdn.attention', 'timed_out');

    expect(($this->rows)())->toBe([])->and(($this->emails)())->toBe([]);
});

test('two workers with the same email send it once', function () {
    $repair = ($this->breakQueue)();
    ($this->reject)();
    $repair();
    $send = fn () => app()->call([new SendInvoiceNotification($this->company->id, ($this->rows)()[0]->id), 'handle']);
    // The second worker starts while the first one is talking to the mail server.
    $runs = 0;
    Event::listen(function (MessageSending $event) use ($send, &$runs): void {
        if (++$runs === 1) {
            $send();
        }
    });

    $send();

    expect($runs)->toBe(1)->and(($this->emails)())->toHaveCount(1);
});

test('T-25: a job of another company does not send the email', function () {
    $repair = ($this->breakQueue)();
    ($this->reject)();
    $repair();

    app()->call([new SendInvoiceNotification(Company::factory()->create()->id, ($this->rows)()[0]->id), 'handle']);

    expect(($this->emails)())->toBe([])->and(($this->rows)()[0]->claimed_until)->toBeNull();
});

test('missed emails are looked for every five minutes', function () {
    $scheduled = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, MISSED));

    expect($scheduled?->expression)->toBe('*/5 * * * *');
});

test('a mail server gets ten seconds to answer', function () {
    expect(config('mail.mailers.smtp.timeout'))->toBe(10);
});
