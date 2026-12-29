<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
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

const LHDN = 'https://api.myinvois.test/api/v1.0';

const SUBMIT_URL = LHDN.'/documentsubmissions/';

const ACCEPTED = ['submissionUid' => 'SUBMISSION1', 'acceptedDocuments' => [['uuid' => 'DOCUMENT1', 'invoiceCodeNumber' => 'INV-000001']], 'rejectedDocuments' => []];

const FOUND = ['uuid' => 'DOCUMENT0', 'submissionUid' => 'SUBMISSION0', 'internalId' => 'INV-000001', 'status' => 'Valid'];

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    // Issued before the company is connected, so that nothing is sent yet.
    $this->invoice = issuedIn($this->company);
    $this->url = "/api/companies/{$this->company->id}/invoices/{$this->invoice->id}";
    $this->connect = fn (array $details = []): MyInvoisConnection => currentCompany()
        ->runFor($this->company, fn () => MyInvoisConnection::factory()->create($details));

    // Each answer is used once, in this order, and the last one stays.
    $this->submitAnswers = [];
    $this->searchAnswers = [];
    $next = function (array &$answers): mixed {
        $answer = count($answers) > 1 ? array_shift($answers) : $answers[0];

        return $answer instanceof Closure ? $answer() : $answer;
    };
    Http::fake([
        '*/connect/token' => fn () => ($this->login ?? fn () => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]))(),
        SUBMIT_URL => fn () => $next($this->submitAnswers),
        LHDN.'/documents/search*' => fn () => $next($this->searchAnswers),
    ]);
    $this->accept = fn () => Http::response(ACCEPTED, 202);
    $this->find = fn (array ...$found) => fn () => Http::response(['result' => $found, 'metadata' => ['totalPages' => 1, 'totalCount' => count($found)]]);
    $this->sent = fn (): array => Http::recorded(fn (Request $request): bool => $request->url() === SUBMIT_URL)
        ->map(fn (array $pair): array => $pair[0]->data())->values()->all();

    // Runs the job as a worker does, and gives it back to see what became of it.
    $this->work = function (int $attempt = 1): SubmitInvoice {
        $job = (new SubmitInvoice($this->company->id, $this->invoice->id))->withFakeQueueInteractions();
        $job->job->attempts = $attempt;
        app()->call([$job, 'handle']);

        return $job;
    };
    $this->status = fn (): string => DB::table('sales_documents')->where('id', $this->invoice->id)->value('status');
    $this->row = fn (): ?stdClass => DB::table('myinvois_submissions')->orderByDesc('id')->first();
    $this->shown = fn (): array => $this->getJson($this->url)->assertOk()->json('data.lhdn');
    $this->send = fn (): TestResponse => $this->postJson("{$this->url}/send");
});

test('sends an issued invoice, and keeps the IDs that LHDN gives it', function () {
    ($this->connect)();
    $this->submitAnswers = [$this->accept];

    ($this->work)()->assertNotReleased();

    [$request] = ($this->sent)();
    $document = base64_decode($request['documents'][0]['document']);
    expect($request['documents'])->toHaveCount(1)
        ->and($request['documents'][0])->toMatchArray(['format' => 'JSON', 'documentHash' => hash('sha256', $document), 'codeNumber' => 'INV-000001'])
        ->and(json_decode($document, true)['Invoice'][0])->toMatchArray([
            'ID' => [['_' => 'INV-000001']], 'IssueDate' => [['_' => '2026-12-27']], 'IssueTime' => [['_' => '02:00:00Z']],
        ])
        ->and(($this->status)())->toBe('submitted')
        ->and(($this->row)())->toMatchObject(['status' => 'accepted', 'submission_uid' => 'SUBMISSION1', 'document_uuid' => 'DOCUMENT1', 'document_hash' => hash('sha256', $document), 'locked_until' => null])
        ->and(($this->shown)())->toMatchArray(['uuid' => 'DOCUMENT1', 'submitted_at' => '2026-12-27T02:00:00.000000Z', 'problem' => null, 'errors' => []]);
    Http::assertSent(fn (Request $sent): bool => $sent->url() === SUBMIT_URL && $sent->hasHeader('Authorization', 'Bearer the-token'));
    $this->assertDatabaseHas('audit_logs', ['action' => 'submitted', 'subject_type' => 'invoice', 'subject_id' => $this->invoice->id, 'user_id' => null]);
});

test('each attempt to send is logged, and nothing else', function () {
    ($this->connect)();
    $logins = [503];
    $this->login = function () use (&$logins) {
        return Http::response(['access_token' => 'the-token', 'expires_in' => 3600], array_shift($logins) ?? 200);
    };
    $attempts = fn (): int => DB::table('audit_logs')->where('action', 'sent')->where('subject_id', $this->invoice->id)->whereNull('user_id')->count();
    $this->submitAnswers = [fn () => Http::response('', 429), fn () => Http::response('', 401), fn () => Http::failedConnection()];
    $this->searchAnswers = [fn () => Http::response('', 500)];

    // A failed login, a 429, a refused token, a lost answer and a search.
    foreach ([0, 1, 2, 3, 3] as $index => $count) {
        ($this->work)($index + 1);
        $this->travel(1)->hours();
        expect($attempts())->toBe($count);
    }
    expect(($this->sent)())->toHaveCount(3);
});

test('an attempt is logged before LHDN gets it, so that a crash leaves a trace', function () {
    ($this->connect)();
    $logged = null;
    $this->submitAnswers = [function () use (&$logged) {
        $logged = DB::table('audit_logs')->where('action', 'sent')->count();

        return Http::response(ACCEPTED, 202);
    }];

    ($this->work)();

    expect($logged)->toBe(1);
});

test('issuing an invoice of a connected company sends it at once', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::response([...ACCEPTED, 'acceptedDocuments' => [['uuid' => 'DOCUMENT2', 'invoiceCodeNumber' => 'INV-000002']]], 202)];

    $invoice = issuedIn($this->company);

    expect(DB::table('sales_documents')->where('id', $invoice->id)->value('status'))->toBe('submitted');
});

test('sends nothing for a company that is not connected, or an invoice that LHDN has', function () {
    ($this->work)()->assertNotReleased();
    expect(($this->row)())->toBeNull()->and(($this->shown)()['is_connected'])->toBeFalse();

    ($this->connect)();
    $this->submitAnswers = [$this->accept];
    ($this->work)();
    ($this->work)();

    expect(($this->sent)())->toHaveCount(1);
});

test('shows why LHDN rejected an invoice, and keeps the reasons encrypted', function (Closure $answer, array $errors) {
    ($this->connect)();
    $this->submitAnswers = [$answer];

    ($this->work)()->assertNotReleased();

    expect(($this->status)())->toBe('rejected')
        ->and(($this->shown)()['errors'])->toBe($errors)
        ->and(json_encode(($this->row)()))->not->toContain($errors[0]['message']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'rejected', 'subject_id' => $this->invoice->id]);
})->with([
    'with several reasons' => [fn () => Http::response(['submissionUid' => null, 'acceptedDocuments' => [], 'rejectedDocuments' => [[
        'invoiceCodeNumber' => 'INV-000001',
        'error' => ['errorCode' => 'Error03', 'error' => 'Step03', 'innerError' => [
            ['errorCode' => 'CF321', 'error' => 'Wrong date'], ['errorCode' => 'CV317', 'error' => 'Wrong state'],
        ]],
    ]]], 202), [['code' => 'CF321', 'message' => 'Wrong date'], ['code' => 'CV317', 'message' => 'Wrong state']]],
    // The real answer of the sandbox on 2026-12-28, which has other names than the documentation.
    'in the shape of the sandbox' => [fn () => Http::response(['submissionUid' => null, 'acceptedDocuments' => [], 'rejectedDocuments' => [[
        'invoiceCodeNumber' => 'INV-000001',
        'error' => ['code' => '2', 'message' => 'Validation Error', 'target' => 'INV-000001', 'propertyPath' => null, 'details' => [
            ['code' => 'CF340', 'message' => 'City is required. - BUYER', 'target' => 'CityName', 'propertyPath' => 'Invoice', 'details' => null],
        ]],
    ]]], 202), [['code' => 'CF340', 'message' => 'City is required. - BUYER']]],
    'as a whole' => [fn () => Http::response(['error' => ['errorCode' => 'IncorrectSubmitter', 'error' => 'Not your TIN', 'innerError' => null]], 403),
        [['code' => 'IncorrectSubmitter', 'message' => 'Not your TIN']]],
    'in plain text' => [fn () => Http::response(['error' => 'Not allowed'], 403), [['code' => null, 'message' => 'Not allowed']]],
    'without a reason' => [fn () => Http::response('', 400), [['code' => null, 'message' => 'LHDN gave no reason.']]],
]);

test('after a lost answer it looks for the invoice first, and never sends it twice', function (Closure $lost) {
    ($this->connect)();
    $this->submitAnswers = [$lost];
    $this->searchAnswers = [($this->find)([...FOUND, 'internalId' => 'INV-000009'], FOUND)];

    ($this->work)()->assertReleased(60);
    expect(($this->status)())->toBe('queued')->and(($this->shown)())->toMatchArray(['problem' => 'unavailable', 'retry_at' => '2026-12-27T02:01:00.000000Z']);

    $this->travel(60)->seconds();
    ($this->work)(2)->assertNotReleased();

    expect(($this->sent)())->toHaveCount(1)->and(($this->status)())->toBe('submitted')
        ->and(($this->row)())->toMatchObject(['document_uuid' => 'DOCUMENT0', 'submission_uid' => 'SUBMISSION0']);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'documents/search')
        && $request['issueDateFrom'] === '2026-12-27T01:59:59Z' && $request['issueDateTo'] === '2026-12-27T02:00:01Z');
})->with([
    'no answer' => [fn () => Http::failedConnection()],
    'an error' => [fn () => Http::response('Down', 503)],
    // The real answer of the sandbox on 2026-12-28.
    'a duplicate in the shape of the sandbox' => [fn () => Http::response(['error' => 'Request payload is identical to a previous payload sent in the last 10 Min. Try to submit payload after 590 seconds.'], 422)],
    'a duplicate' => [fn () => Http::response(['error' => ['errorCode' => 'DuplicateSubmission']], 422)],
    'a timeout at LHDN' => [fn () => Http::response('', 408)],
    'an answer about nothing' => [fn () => Http::response(['acceptedDocuments' => [], 'rejectedDocuments' => []], 202)],
]);

test('sends exactly the same again when LHDN does not have it, so that LHDN can still recognise it', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::failedConnection(), $this->accept];
    $this->searchAnswers = [($this->find)()];

    ($this->work)();
    $this->travel(30)->minutes();
    ($this->work)(2);

    [$first, $second] = ($this->sent)();
    expect($second)->toBe($first)->and(($this->status)())->toBe('submitted');
    $this->assertDatabaseCount('myinvois_submissions', 1);
});

test('starts over with a new moment of issue once LHDN would no longer recognise it', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::failedConnection(), $this->accept];
    $this->searchAnswers = [($this->find)()];

    ($this->work)();
    $this->travel(121)->minutes();
    ($this->work)(2);

    [$first, $second] = ($this->sent)();
    expect($second)->not->toBe($first)
        ->and(DB::table('myinvois_submissions')->orderBy('id')->pluck('status')->all())->toBe(['lost', 'accepted']);
});

test('an unclear answer and an unclear search require reconciliation, and it is never sent again by itself', function (Closure $answer, int $delay = 300) {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::failedConnection()];
    $this->searchAnswers = [$answer];
    ($this->work)();
    $this->travel(60)->seconds();

    ($this->work)(2)->assertReleased($delay);
    expect(($this->status)())->toBe('needs_reconciliation')->and(($this->row)()->sent_at)->not->toBeNull();
    $this->assertDatabaseHas('audit_logs', ['action' => 'needs_reconciliation', 'subject_id' => $this->invoice->id, 'user_id' => null]);

    // Later the search works, and even then only the user may decide to send it again.
    $this->travel(300)->seconds();
    $this->searchAnswers = [($this->find)()];
    ($this->work)(3)->assertNotReleased();

    expect(($this->sent)())->toHaveCount(1)
        ->and(($this->status)())->toBe('needs_reconciliation')
        ->and(($this->shown)())->toMatchArray(['problem' => 'not_found', 'retry_at' => null]);
})->with([
    'no answer' => [fn () => Http::failedConnection()],
    'an error' => [fn () => Http::response('', 500)],
    'an unknown answer' => [fn () => Http::response(['x' => 1])],
    'a refused token' => [fn () => Http::response('', 401)],
    // This is no failure, so the delay does not grow.
    'too many searches' => [fn () => Http::response('', 429), 60],
    'only a part of the list' => [fn () => Http::response(['result' => [], 'metadata' => ['totalPages' => 2, 'totalCount' => 101]])],
]);

test('an invoice that requires reconciliation is submitted once a later search finds it', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::failedConnection()];
    $this->searchAnswers = [fn () => Http::response('', 500), ($this->find)(FOUND)];

    foreach ([60, 300, 900] as $index => $delay) {
        ($this->work)($index + 1);
        $this->travel($delay)->seconds();
    }

    expect(($this->sent)())->toHaveCount(1)->and(($this->status)())->toBe('submitted')
        ->and(($this->row)()->document_uuid)->toBe('DOCUMENT0');
});

test('an unclear answer requires reconciliation too when the app cannot log in to search', function (Closure $login) {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::failedConnection()];
    ($this->work)();
    // The token of the first login is no longer valid by then.
    $this->travel(2)->hours();
    $this->login = $login;

    ($this->work)(2);

    expect(($this->sent)())->toHaveCount(1)->and(($this->status)())->toBe('needs_reconciliation');
})->with([
    'refused' => [fn () => Http::response(['error' => 'invalid_client'], 400)],
    'unavailable' => [fn () => Http::response('', 503)],
]);

test('an unclear answer requires reconciliation when the job ends before a search', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::failedConnection()];
    ($this->work)();
    $this->travel(1)->days();

    (new SubmitInvoice($this->company->id, $this->invoice->id))->failed(new MaxAttemptsExceededException('Too long'));

    expect(($this->status)())->toBe('needs_reconciliation');
});

test('the button searches again, and sends an invoice that requires reconciliation only when LHDN does not have it', function (Closure $search, string $status, int $sent) {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::failedConnection(), $this->accept];
    $this->searchAnswers = [fn () => Http::response('', 500)];
    ($this->work)();
    $this->travel(60)->seconds();
    ($this->work)(2);
    $this->searchAnswers = [$search];

    ($this->send)()->assertOk();

    expect(($this->status)())->toBe($status)->and(($this->sent)())->toHaveCount($sent);
})->with([
    'LHDN has it' => [fn () => Http::response(['result' => [FOUND], 'metadata' => ['totalPages' => 1]]), 'submitted', 1],
    'LHDN does not have it' => [fn () => Http::response(['result' => [], 'metadata' => ['totalPages' => 1]]), 'submitted', 2],
    'still unclear' => [fn () => Http::response('', 500), 'needs_reconciliation', 1],
]);

test('a worker that stopped in the middle is treated like a lost answer', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => throw new Error('Killed'), fn () => throw new LogicException('Sent twice')];
    $this->searchAnswers = [($this->find)(FOUND)];
    expect(fn () => ($this->work)())->toThrow(Error::class);

    // Another worker could still be busy, so it waits first.
    ($this->work)(2)->assertReleased(80);
    $this->travel(81)->seconds();
    ($this->work)(3)->assertNotReleased();

    expect(($this->row)()->document_uuid)->toBe('DOCUMENT0');
});

test('waits as long as LHDN asks, and then sends without a search', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::response('', 429, ['Retry-After' => '400']), $this->accept];

    ($this->work)()->assertReleased(400);
    $this->travel(400)->seconds();
    ($this->work)(2);

    expect(($this->status)())->toBe('submitted');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'search'));
});

test('T-12: a wait that LHDN asks for does not count as a try', function (array $body, array $headers, int $wait) {
    ($this->connect)();
    $busy = fn () => Http::response($body, 429, $headers);
    $this->submitAnswers = [...array_fill(0, 5, $busy), fn () => Http::failedConnection()];
    $this->searchAnswers = [fn () => Http::response('', 500)];

    // Five waits, and then the delays of a first, second and third failure.
    foreach ([...array_fill(0, 5, $wait), 60, 300, 900] as $index => $delay) {
        ($this->work)($index + 1)->assertReleased($delay);
        $this->travel($delay)->seconds();
    }

    expect(($this->sent)())->toHaveCount(6);
})->with([
    'header' => [[], ['Retry-After' => '120'], 120],
    // As in the sandbox. Its exact words were not saved, so the app does not read them.
    'message only' => [['message' => 'Invented words with 120 seconds'], [], 60],
    'neither' => [[], [], 60],
]);

test('T-12: LHDN is asked again after a minute at the earliest, and impossible times are ignored', function (string $retryAfter, int $wait) {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::response('', 429, ['Retry-After' => $retryAfter])];

    ($this->work)()->assertReleased($wait);
})->with([
    'a date' => ['Sun, 27 Dec 2026 02:05:00 GMT', 300],
    'a whole day' => ['86400', 86400],
    'too short' => ['5', 60],
    'zero' => ['0', 60],
    'negative' => ['-300', 60],
    'more than a day' => ['86401', 60],
    'more than a number can hold' => ['99999999999999999999999', 60],
    'a date in the past' => ['Sun, 27 Dec 2026 01:00:00 GMT', 60],
    'a date far away' => ['Sun, 27 Dec 2099 01:00:00 GMT', 60],
    'words' => ['tomorrow', 60],
]);

test('T-12: a login that LHDN is too busy for does not count as a try either', function () {
    ($this->connect)();
    $logins = [429, 429, 429, 503, 503];
    $this->login = function () use (&$logins) {
        return Http::response('', array_shift($logins));
    };

    foreach ([60, 60, 60, 60, 300] as $index => $delay) {
        ($this->work)($index + 1)->assertReleased($delay);
        $this->travel($delay)->seconds();
    }
});

test('T-12: a wait never goes past the day, and LHDN is not asked too early for that', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::response('', 429, ['Retry-After' => '36000'])];
    SubmitInvoice::dispatch($this->company->id, $this->invoice->id)->onConnection('database');
    $work = fn () => $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])->assertSuccessful();
    foreach (range(1, 2) as $turn) {
        $work();
        $this->travel(10)->hours();
    }

    // Four hours are left, so the job only comes back to end.
    $work();
    expect(($this->shown)()['retry_at'])->toBe('2026-12-28T02:00:01.000000Z');
    $this->travelTo('2026-12-28 02:00:01');
    $work();

    $this->assertDatabaseCount('jobs', 0);
    expect(($this->sent)())->toHaveCount(3)
        ->and(($this->shown)())->toMatchArray(['problem' => 'unavailable', 'retry_at' => null]);
});

test('T-12: a wait between two failures is as long as LHDN asks, and the delays go on after it', function () {
    ($this->connect)();
    $logins = [503, 503, 200];
    $this->login = function () use (&$logins) {
        return Http::response(['access_token' => 'the-token', 'expires_in' => 3600], array_shift($logins));
    };
    $this->submitAnswers = [fn () => Http::response('', 429, ['Retry-After' => '120']), fn () => Http::failedConnection()];

    foreach ([60, 300, 120, 900] as $index => $delay) {
        ($this->work)($index + 1)->assertReleased($delay);
        $this->travel($delay)->seconds();
    }
});

test('T-12: a wait that LHDN asks for during a search does not count either', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::failedConnection()];
    $busy = fn () => Http::response('', 429, ['Retry-After' => '120']);
    $this->searchAnswers = [$busy, $busy, $busy, fn () => Http::failedConnection()];

    foreach ([60, 120, 120, 120, 300] as $index => $delay) {
        ($this->work)($index + 1)->assertReleased($delay);
        $this->travel($delay)->seconds();
    }
});

test('T-12: a new job starts with the first delay again', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::response('', 429, ['Retry-After' => '120']), fn () => Http::failedConnection()];
    $this->searchAnswers = [fn () => Http::failedConnection()];
    ($this->work)()->assertReleased(120);
    $this->travel(120)->seconds();

    foreach ([60, 300] as $index => $delay) {
        ($this->work)($index + 1)->assertReleased($delay);
        $this->travel($delay)->seconds();
    }
});

test('T-12: a real worker stops after a day, also when LHDN only ever asks to wait', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::response('', 429, ['Retry-After' => '7200'])];
    SubmitInvoice::dispatch($this->company->id, $this->invoice->id)->onConnection('database');
    $work = fn () => $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])->assertSuccessful();

    foreach (range(0, 11) as $turn) {
        $work();
        $this->travel(2)->hours();
    }
    $this->assertDatabaseCount('jobs', 1);
    expect(($this->sent)())->toHaveCount(12)->and(($this->shown)()['problem'])->toBe('unavailable');

    $this->travel(1)->seconds();
    $work();

    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('failed_jobs', 1);
    expect(($this->sent)())->toHaveCount(12)
        ->and(($this->status)())->toBe('queued')
        ->and(($this->shown)())->toMatchArray(['problem' => 'unavailable', 'retry_at' => null]);
});

test('a busy answer to a second copy does not make it forget the first', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::failedConnection(), fn () => Http::response('', 429)];
    $this->searchAnswers = [($this->find)(), ($this->find)(FOUND)];

    foreach ([1, 2, 3] as $attempt) {
        ($this->work)($attempt);
        $this->travel(15)->minutes();
    }

    expect(($this->sent)())->toHaveCount(2)->and(($this->row)()->document_uuid)->toBe('DOCUMENT0');
});

test('waits longer after each failure', function () {
    ($this->connect)();
    $this->login = fn () => Http::response('', 503);

    foreach ([60, 300, 900, 1800, 3600, 3600] as $index => $delay) {
        ($this->work)($index + 1)->assertReleased($delay);
        $this->travel($delay)->seconds();
    }

    expect(($this->sent)())->toBe([]);
});

test('T-23: an older invoice that is too large is rejected with the reason, and never sent', function () {
    ($this->connect)();
    // Issued before the size was checked.
    DB::table('sales_document_lines')->update(['description' => str_repeat('电', 300), 'tax_exemption_reason' => str_repeat('电', 300), 'tax_type_code' => 'E']);
    $line = (array) DB::table('sales_document_lines')->sole();
    DB::table('sales_document_lines')->insert(array_map(
        fn (int $position): array => [...$line, 'id' => (string) str()->ulid(), 'position' => $position], range(2, 150),
    ));

    ($this->work)()->assertNotReleased();

    expect(($this->sent)())->toBe([])
        ->and(($this->status)())->toBe('rejected')
        ->and(($this->row)()->sent_at)->toBeNull()
        ->and(($this->shown)()['errors'])->toBe([[
            'code' => null, 'message' => 'The app did not send this invoice, because it is larger than the 300 KB that LHDN accepts.',
        ]]);
});

test('logs in again when LHDN no longer accepts the token', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::response('', 401), $this->accept];

    ($this->work)()->assertReleased(60);
    $this->travel(60)->seconds();
    ($this->work)(2);

    expect(($this->status)())->toBe('submitted');
    Http::assertSentCount(4);
});

test('stops when LHDN refuses the login, and says so', function () {
    Log::spy();
    ($this->connect)();
    $this->login = fn () => Http::response(['error' => 'invalid_client'], 400);

    ($this->work)()->assertNotReleased();

    expect(($this->status)())->toBe('queued')->and(($this->shown)())->toMatchArray(['problem' => 'login_refused', 'retry_at' => null]);
});

test('an older job gives way to a newer one that will try again', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::response('', 429, ['Retry-After' => '900'])];
    ($this->work)()->assertReleased(900);

    $this->travel(60)->seconds();
    ($this->work)(2)->assertNotReleased();

    expect(($this->sent)())->toHaveCount(1);
});

test('promises no other try once the company is disconnected', function () {
    $connection = ($this->connect)();
    $this->login = fn () => Http::response('', 503);
    ($this->work)();
    $this->travel(60)->seconds();
    currentCompany()->runFor($this->company, fn () => $connection->delete());

    ($this->work)(2)->assertNotReleased();

    expect(($this->shown)())->toMatchArray(['is_connected' => false, 'problem' => null, 'retry_at' => null]);
});

test('gives up after a day, and says so', function () {
    ($this->connect)();
    $this->login = fn () => Http::response('', 503);
    $job = ($this->work)();
    expect($job->retryUntil()->equalTo(now()->addDay()))->toBeTrue();
    $this->travel(1)->days();

    $job->failed(new MaxAttemptsExceededException('Too long'));

    expect(($this->shown)())->toMatchArray(['problem' => 'unavailable', 'retry_at' => null]);
});

test('an unexpected mistake is shown as one', function () {
    ($this->connect)();
    $this->submitAnswers = [fn () => throw new Error('Oops')];
    expect(fn () => ($this->work)())->toThrow(Error::class);

    (new SubmitInvoice($this->company->id, $this->invoice->id))->failed(new Error('Oops'));

    expect(($this->shown)()['problem'])->toBe('unexpected');
});

test('the button sends an invoice that waits, and one that was rejected', function (bool $isRejected) {
    ($this->connect)();
    $this->submitAnswers = [fn () => Http::response('', 400), $this->accept];
    if ($isRejected) {
        ($this->work)();
    } else {
        array_shift($this->submitAnswers);
    }

    ($this->send)()->assertOk();

    expect(($this->status)())->toBe('submitted');
    $this->assertDatabaseHas('audit_logs', ['action' => 'send_requested', 'subject_id' => $this->invoice->id, 'user_id' => $this->user->id]);
})->with(['waiting' => false, 'rejected' => true]);

test('the button does nothing for an invoice that LHDN has', function () {
    ($this->connect)();
    $this->submitAnswers = [$this->accept];
    ($this->send)()->assertOk();

    Queue::fake();
    ($this->send)()->assertOk()->assertJsonPath('data.status', 'submitted');

    Queue::assertNothingPushed();
});

test('the button says why it cannot send', function () {
    ($this->send)()->assertConflict()->assertJsonPath('message', 'Connect this company to MyInvois first.');

    ($this->connect)();
    $draft = draftIn($this->company);
    $this->postJson("/api/companies/{$this->company->id}/invoices/{$draft->id}/send")
        ->assertConflict()->assertJsonPath('message', 'Issue this invoice first. A draft cannot be sent to LHDN.');
});

test('the invoice list can show only submitted or rejected invoices', function () {
    ($this->connect)();
    $this->submitAnswers = [$this->accept];
    ($this->work)();

    $list = "/api/companies/{$this->company->id}/invoices?status=";
    $this->getJson("{$list}submitted")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("{$list}rejected")->assertOk()->assertJsonCount(0, 'data');
});
