<?php

use App\Actions\CheckValidation;
use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Jobs\FetchValidationResult;
use App\Jobs\SubmitInvoice;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const RESULT_API = 'https://api.myinvois.test/api/v1.0';

const RESULT_URL = RESULT_API.'/documentsubmissions/SUBMISSION1?pageSize=100';

const REASONS_URL = RESULT_API.'/documents/DOCUMENT1/details';

const VALID = ['uuid' => 'DOCUMENT1', 'status' => 'Valid', 'longId' => 'LONG1', 'dateTimeValidated' => '2026-12-27T02:00:03.1234567Z'];

const REASONS = ['uuid' => 'DOCUMENT1', 'status' => 'Invalid', 'dateTimeValidated' => '2026-12-27T02:00:03Z', 'validationResults' => [
    'status' => 'Invalid',
    'validationSteps' => [
        ['name' => 'Step03-Core Fields Validator', 'status' => 'Valid'],
        ['name' => 'Step04-Code Field Validator', 'status' => 'Invalid', 'error' => [
            'errorCode' => 'Error04', 'error' => 'Step04-Invalid Code Field Validator',
            'innerError' => [['errorCode' => 'CV317', 'error' => 'Wrong state', 'innerError' => null]],
        ]],
        ['name' => 'Step05-Taxpayer Validator', 'status' => 'Invalid', 'error' => ['errorCode' => 'ERR406', 'error' => 'Wrong buyer TIN', 'innerError' => null]],
    ],
]];

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->invoice = issuedIn($this->company);
    $this->url = "/api/companies/{$this->company->id}/invoices/{$this->invoice->id}";
    $this->connection = currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());

    // The answers of LHDN, which a test may replace at any time.
    $this->login = fn () => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]);
    $this->result = fn () => throw new LogicException('Not asked for');
    $this->reasons = fn () => throw new LogicException('Not asked for');
    Http::fake([
        '*/connect/token' => fn () => ($this->login)(),
        RESULT_API.'/documentsubmissions/' => fn () => Http::response([
            'submissionUid' => 'SUBMISSION1', 'acceptedDocuments' => [['uuid' => 'DOCUMENT1', 'invoiceCodeNumber' => 'INV-000001']],
        ], 202),
        RESULT_URL => fn () => ($this->result)(),
        REASONS_URL => fn () => ($this->reasons)(),
    ]);
    $this->answer = fn (array $document, string $overall = 'in progress') => fn () => Http::response([
        'submissionUid' => 'SUBMISSION1', 'documentCount' => 1, 'overallStatus' => $overall, 'documentSummary' => [$document],
    ]);
    $this->inProgress = ($this->answer)(['uuid' => 'DOCUMENT1', 'status' => 'Submitted']);

    // LHDN takes the invoice, and the first check is five seconds later.
    app()->call([new SubmitInvoice($this->company->id, $this->invoice->id), 'handle']);
    $this->travel(5)->seconds();

    $this->work = function (int $attempt = 1): FetchValidationResult {
        $job = (new FetchValidationResult($this->company->id, $this->invoice->id))->withFakeQueueInteractions();
        $job->job->attempts = $attempt;
        app()->call([$job, 'handle']);

        return $job;
    };
    $this->status = fn (): string => DB::table('sales_documents')->where('id', $this->invoice->id)->value('status');
    $this->row = fn (): stdClass => DB::table('myinvois_submissions')->sole();
    $this->shown = fn (): array => $this->getJson($this->url)->assertOk()->json('data.lhdn');
    $this->check = fn (): TestResponse => $this->postJson("{$this->url}/check");
    $this->asked = fn (string $url): int => Http::recorded(fn (Request $request): bool => $request->url() === $url)->count();
});

test('asks for the result five seconds after LHDN took the invoice', function () {
    DB::table('sales_documents')->where('id', $this->invoice->id)->update(['status' => 'queued']);
    DB::table('myinvois_submissions')->delete();
    Queue::fake();

    app()->call([new SubmitInvoice($this->company->id, $this->invoice->id), 'handle']);

    Queue::assertPushed(FetchValidationResult::class, fn (FetchValidationResult $job): bool => $job->invoiceId === $this->invoice->id && $job->delay === 5);
    expect(($this->shown)()['retry_at'])->toBe(now()->addSeconds(5)->toJSON());
});

test('a valid invoice keeps the time and the long ID', function () {
    $this->result = ($this->answer)(VALID, 'valid');

    ($this->work)()->assertNotReleased();

    expect(($this->status)())->toBe('valid')
        ->and(($this->row)())->toMatchObject([
            'status' => 'accepted', 'long_id' => 'LONG1', 'validated_at' => '2026-12-27 02:00:03', 'problem' => null, 'retry_at' => null, 'errors' => null,
        ])
        ->and(($this->shown)())->toMatchArray([
            'uuid' => 'DOCUMENT1', 'submitted_at' => '2026-12-27T02:00:00.000000Z', 'validated_at' => '2026-12-27T02:00:03.000000Z', 'errors' => [],
            'validation_link' => 'https://portal.myinvois.test/DOCUMENT1/share/LONG1',
        ])
        ->and(($this->asked)(REASONS_URL))->toBe(0);
    Http::assertSent(fn (Request $request): bool => $request->url() === RESULT_URL && $request->hasHeader('Authorization', 'Bearer the-token'));
    $this->assertDatabaseHas('audit_logs', ['action' => 'valid', 'subject_type' => 'invoice', 'subject_id' => $this->invoice->id, 'user_id' => null]);
});

test('an invalid invoice shows the reasons of every step, and keeps them encrypted', function () {
    $this->result = ($this->answer)(['uuid' => 'DOCUMENT1', 'status' => 'Invalid'], 'invalid');
    $this->reasons = fn () => Http::response(REASONS);

    ($this->work)()->assertNotReleased();

    expect(($this->status)())->toBe('invalid')
        ->and(($this->shown)()['errors'])->toBe([['code' => 'CV317', 'message' => 'Wrong state'], ['code' => 'ERR406', 'message' => 'Wrong buyer TIN']])
        ->and(($this->shown)()['validated_at'])->toBe('2026-12-27T02:00:03.000000Z')
        ->and(json_encode(($this->row)()))->not->toContain('Wrong state')
        ->and(($this->row)()->long_id)->toBeNull();
    $this->assertDatabaseHas('audit_logs', ['action' => 'invalid', 'subject_id' => $this->invoice->id, 'user_id' => null]);
});

test('an invalid invoice without reasons says that LHDN gave none', function (array $details) {
    $this->result = ($this->answer)(['uuid' => 'DOCUMENT1', 'status' => 'Invalid'], 'invalid');
    $this->reasons = fn () => Http::response(['uuid' => 'DOCUMENT1', 'status' => 'Invalid', ...$details]);

    ($this->work)();

    expect(($this->status)())->toBe('invalid')->and(($this->shown)()['errors'])->toBe([['code' => null, 'message' => 'LHDN gave no reason.']]);
})->with([
    'no results' => [[]],
    'no steps' => [['validationResults' => ['status' => 'Invalid', 'validationSteps' => null]]],
    'a step without an error' => [['validationResults' => ['validationSteps' => [['status' => 'Invalid']]]]],
]);

test('says that it is invalid while the reasons cannot be loaded, and gets them later', function (Closure $failure) {
    $this->result = ($this->answer)(['uuid' => 'DOCUMENT1', 'status' => 'Invalid'], 'invalid');
    $this->reasons = $failure;

    ($this->work)()->assertReleased(5);
    expect(($this->status)())->toBe('submitted')->and(($this->shown)()['problem'])->toBe('reasons_missing');

    $this->travel(5)->seconds();
    $this->reasons = fn () => Http::response(REASONS);
    ($this->work)(2)->assertNotReleased();
    expect(($this->status)())->toBe('invalid')->and(($this->shown)())->toMatchArray(['problem' => null, 'retry_at' => null]);
})->with([
    'no answer' => [fn () => Http::failedConnection()],
    'an error' => [fn () => Http::response('', 500)],
    'not found' => [fn () => Http::response('', 404)],
]);

test('waits longer each time while LHDN is not done', function () {
    $this->result = $this->inProgress;

    foreach ([5, 10, 30, 60, 300, 900, 1800, 3600, 3600] as $index => $delay) {
        ($this->work)($index + 1)->assertReleased($delay);
        expect(($this->shown)())->toMatchArray(['problem' => null, 'retry_at' => now()->addSeconds($delay)->toJSON()]);
        $this->travel($delay)->seconds();
    }

    expect(($this->status)())->toBe('submitted');
});

test('an unclear answer never decides anything', function (Closure $answer) {
    $this->result = $answer;

    ($this->work)()->assertReleased(5);

    expect(($this->status)())->toBe('submitted')->and(($this->shown)()['problem'])->toBe('unavailable');
})->with([
    'no answer' => [fn () => Http::failedConnection()],
    'an error' => [fn () => Http::response('', 503)],
    'not found' => [fn () => Http::response('', 404)],
    'no JSON' => [fn () => Http::response('Hello')],
    'another document' => [fn () => Http::response(['overallStatus' => 'valid', 'documentSummary' => [[...VALID, 'uuid' => 'DOCUMENT9']]])],
    'an unknown status' => [fn () => Http::response(['documentSummary' => [['uuid' => 'DOCUMENT1', 'status' => 'Odd']]])],
    'a status that is no text' => [fn () => Http::response(['documentSummary' => [['uuid' => 'DOCUMENT1', 'status' => ['Valid']]]])],
]);

test('a submission in progress that lists no documents yet is not a problem', function (string $overallStatus) {
    $this->result = fn () => Http::response(['overallStatus' => $overallStatus, 'documentSummary' => []]);

    ($this->work)()->assertReleased(5);

    expect(($this->shown)()['problem'])->toBeNull();
})->with(['as documented' => 'in progress', 'as in the sandbox' => 'InProgress']);

test('waits as long as LHDN asks', function () {
    $this->result = fn () => Http::response('', 429, ['Retry-After' => '400']);

    ($this->work)()->assertReleased(400);
});

test('T-12: a wait that LHDN asks for during a check does not count as a try', function (array $headers, int $wait) {
    $busy = fn () => Http::response('', 429, $headers);
    $answers = [...array_fill(0, 7, $busy), ...array_fill(0, 3, $this->inProgress)];
    $this->result = function () use (&$answers) {
        return array_shift($answers)();
    };

    // Seven waits, and then the first delays, as if there had been none.
    foreach ([...array_fill(0, 7, $wait), 5, 10, 30] as $index => $delay) {
        ($this->work)($index + 1)->assertReleased($delay);
        expect(($this->shown)()['retry_at'])->toBe(now()->addSeconds($delay)->toJSON());
        $this->travel($delay)->seconds();
    }
})->with([
    'as long as LHDN says' => [['Retry-After' => '120'], 120],
    'a minute at the earliest' => [['Retry-After' => '5'], 60],
    'a minute when it says nothing' => [[], 60],
]);

test('T-12: a busy answer about the reasons of an invalid invoice does not count as a try', function () {
    $this->result = ($this->answer)(['uuid' => 'DOCUMENT1', 'status' => 'Invalid'], 'invalid');
    $answers = [429, 429, 429, 500, 500];
    $this->reasons = function () use (&$answers) {
        return Http::response('', array_shift($answers));
    };

    foreach ([60, 60, 60, 5, 10] as $index => $delay) {
        ($this->work)($index + 1)->assertReleased($delay);
        expect(($this->shown)()['problem'])->toBe('reasons_missing');
        $this->travel($delay)->seconds();
    }
});

test('T-12: a login that LHDN is too busy for does not count as a try of the check', function () {
    $this->travel(2)->hours();
    $logins = [429, 429, 429, 503, 503];
    $this->login = function () use (&$logins) {
        return Http::response('', array_shift($logins));
    };

    foreach ([60, 60, 60, 5, 10] as $index => $delay) {
        ($this->work)($index + 1)->assertReleased($delay);
        $this->travel($delay)->seconds();
    }
});

test('T-12: a check that the user asks for starts with the first delay again', function () {
    $this->result = fn () => Http::response('', 429);
    ($this->work)()->assertReleased(60);
    Queue::fake();
    ($this->check)()->assertOk()->assertJsonPath('data.lhdn.retry_at', now()->addSeconds(60)->toJSON());
    Queue::assertPushed(FetchValidationResult::class, fn (FetchValidationResult $job): bool => $job->delay === 60);

    $this->travel(60)->seconds();
    $this->result = $this->inProgress;
    foreach ([5, 10] as $index => $delay) {
        ($this->work)($index + 1)->assertReleased($delay);
        $this->travel($delay)->seconds();
    }
});

test('T-12: a real worker stops checking after a day, also when LHDN only ever asks to wait', function () {
    $this->result = fn () => Http::response('', 429, ['Retry-After' => '36000']);
    FetchValidationResult::dispatch($this->company->id, $this->invoice->id)->onConnection('database');
    $start = now()->toImmutable();
    $work = fn () => $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])->assertSuccessful();
    foreach (range(1, 2) as $turn) {
        $work();
        $this->travel(10)->hours();
    }

    // Four hours are left, so the job only comes back to end.
    $work();
    expect(($this->shown)()['retry_at'])->toBe($start->addDay()->addSecond()->toJSON());
    $this->travelTo($start->addDay()->addSecond());
    $work();

    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('failed_jobs', 1);
    expect(($this->asked)(RESULT_URL))->toBe(3)
        ->and(($this->status)())->toBe('submitted')
        ->and(($this->shown)())->toMatchArray(['problem' => 'unavailable', 'retry_at' => null]);
});

test('keeps no time of validation that cannot be right', function (mixed $time) {
    $this->result = ($this->answer)([...VALID, 'dateTimeValidated' => $time], 'valid');

    ($this->work)();

    expect(($this->status)())->toBe('valid')->and(($this->row)()->validated_at)->toBeNull();
})->with(['nothing' => [null], 'the first year' => ['0001-01-01T00:00:00Z'], 'the far future' => ['9999-12-31T00:00:00Z'], 'text' => ['soon'], 'a list' => [[1]]]);

test('asks for the document itself when the ID of the submission is unknown', function () {
    DB::table('myinvois_submissions')->update(['submission_uid' => null]);
    $this->reasons = fn () => Http::response(VALID);

    ($this->work)()->assertNotReleased();

    expect(($this->status)())->toBe('valid')->and(($this->row)()->long_id)->toBe('LONG1')->and(($this->asked)(RESULT_URL))->toBe(0);
});

test('an invoice that was cancelled at LHDN before the app knew its result is cancelled here too', function () {
    $this->result = ($this->answer)([...VALID, 'status' => 'Cancelled', 'cancelDateTime' => '2026-12-27T02:00:04Z', 'documentStatusReason' => 'Wrong buyer']);

    ($this->work)()->assertNotReleased();

    expect(($this->status)())->toBe('cancelled')
        ->and(($this->shown)())->toMatchArray(['problem' => null, 'retry_at' => null])
        ->and($this->getJson($this->url)->json('data.cancellation'))->toMatchArray([
            'cancelled_at' => '2026-12-27T02:00:04.000000Z', 'reason' => 'Wrong buyer',
        ]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'cancelled', 'subject_id' => $this->invoice->id, 'user_id' => null]);
});

test('logs in again when LHDN no longer accepts the token', function () {
    $this->result = fn () => Http::response('', 401);
    ($this->work)()->assertReleased(5);

    $this->travel(5)->seconds();
    $this->result = ($this->answer)(VALID, 'valid');
    ($this->work)(2);

    expect(($this->status)())->toBe('valid')
        ->and(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/connect/token')))->toHaveCount(2);
});

test('says so when it cannot log in', function (Closure $login, string $problem, bool $triesAgain) {
    Log::spy();
    $this->travel(2)->hours();
    $this->login = $login;

    $job = ($this->work)();

    $triesAgain ? $job->assertReleased(5) : $job->assertNotReleased();
    expect(($this->status)())->toBe('submitted')->and(($this->shown)()['problem'])->toBe($problem)
        ->and(($this->shown)()['retry_at'] !== null)->toBe($triesAgain);
})->with([
    'refused' => [fn () => Http::response(['error' => 'invalid_client'], 400), 'login_refused', false],
    'unavailable' => [fn () => Http::response('', 503), 'unavailable', true],
]);

test('stops once the company is disconnected', function () {
    currentCompany()->runFor($this->company, fn () => $this->connection->delete());

    ($this->work)()->assertNotReleased();

    expect(($this->shown)())->toMatchArray(['is_connected' => false, 'problem' => null, 'retry_at' => null]);
});

test('an older job gives way to a newer one that will ask again', function () {
    $this->result = $this->inProgress;
    ($this->work)();

    ($this->work)(2)->assertNotReleased();

    expect(($this->asked)(RESULT_URL))->toBe(1);
});

test('a job that comes after the result asks nothing and changes nothing', function () {
    $this->result = ($this->answer)(VALID, 'valid');
    ($this->work)();

    ($this->work)(2)->assertNotReleased();

    expect(($this->asked)(RESULT_URL))->toBe(1);
    expect(DB::table('audit_logs')->where('action', 'valid')->count())->toBe(1);
});

test('a slow answer does not undo a result that came meanwhile', function () {
    $this->result = function () {
        $this->result = ($this->answer)(VALID, 'valid');
        currentCompany()->runFor($this->company, fn () => app(CheckValidation::class)->handle($this->invoice->id));

        return ($this->inProgress)();
    };

    ($this->work)()->assertNotReleased();

    expect(($this->status)())->toBe('valid')->and(($this->row)()->retry_at)->toBeNull();
});

test('gives up after a day, and promises no other check', function () {
    $this->result = $this->inProgress;
    $job = ($this->work)();
    expect($job->retryUntil()->equalTo(now()->addDay()))->toBeTrue();
    $this->travel(1)->days();

    $job->failed(new MaxAttemptsExceededException('Too long'));

    expect(($this->status)())->toBe('submitted')->and(($this->shown)())->toMatchArray(['problem' => null, 'retry_at' => null]);
});

test('an unexpected mistake is shown as one, unless the result is there', function () {
    $job = new FetchValidationResult($this->company->id, $this->invoice->id);
    $job->failed(new Error('Oops'));
    expect(($this->shown)()['problem'])->toBe('unexpected');

    $this->result = ($this->answer)(VALID, 'valid');
    ($this->work)();
    $job->failed(new Error('Oops'));
    expect(($this->shown)()['problem'])->toBeNull();
});

test('the button asks LHDN at once', function () {
    $this->result = ($this->answer)(VALID, 'valid');

    ($this->check)()->assertOk()->assertJsonPath('data.status', 'valid')->assertJsonPath('data.lhdn.problem', null);

    // Asked again, because somebody may have cancelled it on LHDN's website meanwhile.
    ($this->check)()->assertOk()->assertJsonPath('data.status', 'valid');
    expect(($this->asked)(RESULT_URL))->toBe(2);
});

test('the button asks nothing about an invalid invoice, because that is final', function () {
    DB::table('sales_documents')->where('id', $this->invoice->id)->update(['status' => 'invalid']);

    ($this->check)()->assertOk()->assertJsonPath('data.status', 'invalid');

    expect(($this->asked)(RESULT_URL))->toBe(0);
});

test('the button makes the app ask again by itself while there is no result', function () {
    DB::table('myinvois_submissions')->update(['retry_at' => null]);
    Queue::fake();
    $this->result = $this->inProgress;

    ($this->check)()->assertOk()->assertJsonPath('data.status', 'submitted')
        ->assertJsonPath('data.lhdn.retry_at', now()->addSeconds(5)->toJSON());

    Queue::assertPushed(FetchValidationResult::class, fn (FetchValidationResult $job): bool => $job->delay === 5);
});

test('the button says why it cannot ask', function () {
    currentCompany()->runFor($this->company, fn () => $this->connection->delete());

    ($this->check)()->assertConflict()->assertJsonPath('message', 'Connect this company to MyInvois first.');
});

test('the button asks nothing about an invoice that LHDN does not have', function () {
    DB::table('sales_documents')->where('id', $this->invoice->id)->update(['status' => 'queued']);

    ($this->check)()->assertOk()->assertJsonPath('data.status', 'queued');

    expect(($this->asked)(RESULT_URL))->toBe(0);
});

test('the button of another company finds nothing', function () {
    $other = Company::factory()->create();
    $this->user->companies()->attach($other, ['role' => CompanyRole::Owner]);

    $this->postJson("/api/companies/{$other->id}/invoices/{$this->invoice->id}/check")->assertNotFound();
});

test('an invoice with a result is never sent again', function (string $status) {
    DB::table('sales_documents')->where('id', $this->invoice->id)->update(['status' => $status]);
    Queue::fake();

    $this->postJson("{$this->url}/send")->assertOk()->assertJsonPath('data.status', $status);

    Queue::assertNothingPushed();
})->with(['valid', 'invalid']);

test('the invoice list can show only valid or invalid invoices', function () {
    $this->result = ($this->answer)(VALID, 'valid');
    ($this->work)();

    $list = "/api/companies/{$this->company->id}/invoices?status=";
    $this->getJson("{$list}valid")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("{$list}invalid")->assertOk()->assertJsonCount(0, 'data');
});
