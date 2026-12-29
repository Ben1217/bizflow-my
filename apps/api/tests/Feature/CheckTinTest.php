<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Enums\TinStatus;
use App\Models\Company;
use App\Models\Customer;
use App\Models\MyInvoisConnection;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const TAXPAYER_URL = 'https://api.myinvois.test/api/v1.0/taxpayer/validate/';

const BUYER_TIN = 'C2584563200';

const BUYER_BRN = '201901234567';

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create(COMPANY_DETAILS);
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->customer = customerIn($this->company, CUSTOMER_DETAILS);
    $this->connection = currentCompany()->runFor($this->company, fn () => MyInvoisConnection::factory()->create());
    $this->url = "/api/companies/{$this->company->id}/customers";

    // The answers of LHDN, which a test may replace at any time.
    $this->login = fn () => Http::response(['access_token' => 'the-token', 'expires_in' => 3600]);
    $this->answer = fn () => Http::response();
    Http::fake([
        '*/connect/token' => fn () => ($this->login)(),
        TAXPAYER_URL.'*' => fn (Request $request) => ($this->answer)($request),
    ]);

    $this->check = fn (?Customer $customer = null): TestResponse => $this->postJson("{$this->url}/".($customer ?? $this->customer)->id.'/check-tin');
    $this->stored = fn (?Customer $customer = null): object => DB::table('customers')
        ->where('id', ($customer ?? $this->customer)->id)->first(['tin_status', 'tin_checked_at']);
    $this->remember = fn (TinStatus $status) => DB::table('customers')->where('id', $this->customer->id)
        ->update(['tin_status' => $status->value, 'tin_checked_at' => '2026-12-01 00:00:00']);
    $this->asked = fn (): int => Http::recorded(fn (Request $request) => str_starts_with($request->url(), TAXPAYER_URL))->count();
    // While LHDN takes its time. The inner request ends with no company set, but the outer one still needs its own.
    $this->editMeanwhile = function (array $change): void {
        $this->putJson("{$this->url}/{$this->customer->id}", ($this->fields)($change))->assertOk();
        currentCompany()->set($this->company);
    };
    $this->fields = fn (array $changes = []): array => [...CUSTOMER_DETAILS, ...$changes];
});

test('a TIN that belongs to the ID is saved as valid, with the time', function () {
    ($this->check)()->assertOk()
        ->assertJsonPath('data.tin_status', 'valid')
        ->assertJsonPath('data.tin_checked_at', '2026-12-27T02:00:00.000000Z')
        ->assertJsonPath('data.tin_advice', null)
        ->assertJsonPath('data.tin_check_obstacle', null);

    expect(($this->stored)())->toEqual((object) ['tin_status' => 'valid', 'tin_checked_at' => '2026-12-27 02:00:00']);
    Http::assertSent(fn (Request $request) => $request->url() === TAXPAYER_URL.BUYER_TIN.'?idType=BRN&idValue='.BUYER_BRN
        && $request->method() === 'GET' && $request->hasHeader('Authorization', 'Bearer the-token'));
});

test('404 means that the TIN and the ID do not match', function () {
    $this->answer = fn () => Http::response(status: 404);

    $advice = ($this->check)()->assertOk()->assertJsonPath('data.tin_status', 'invalid')->json('data.tin_advice');

    expect(($this->stored)()->tin_status)->toBe('invalid')
        ->and($advice)->toContain('could not find this TIN together with this ID')->toContain('latest BRN');
});

test('an old BRN is sent as it is, and a failure asks for the latest one', function (int $status, string $path) {
    $customer = customerIn($this->company, ($this->fields)(['id_value' => '123456-A']));
    $this->answer = fn () => Http::response(status: $status);

    $response = ($this->check)($customer);

    expect($response->json($path))->toContain('not in the 12-digit format')->toContain('latest BRN')
        ->and(currentCompany()->runFor($this->company, fn () => $customer->refresh()->id_value))->toBe('123456-A');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'idValue=123456-A'));
})->with([[404, 'data.tin_advice'], [400, 'errors.tin.0']]);

test('the advice about BRNs is left out for other IDs', function () {
    $customer = customerIn($this->company, ($this->fields)(['id_type' => 'NRIC', 'id_value' => '900101015555']));
    $this->answer = fn () => Http::response(status: 404);

    expect(($this->check)($customer)->json('data.tin_advice'))->not->toContain('BRN');
});

test('400 is an error in the input, and changes nothing', function () {
    ($this->remember)(TinStatus::Valid);
    $this->answer = fn () => Http::response(['error' => ['code' => 'BadArgument']], 400);

    ($this->check)()->assertUnprocessable()->assertJsonValidationErrors(['tin' => 'written in a way that LHDN does not accept']);

    expect(($this->stored)())->toEqual((object) ['tin_status' => 'valid', 'tin_checked_at' => '2026-12-01 00:00:00']);
});

test('an answer that says nothing about the TIN never changes the status', function (string $before, Closure $answer, int $status) {
    ($this->remember)(TinStatus::from($before));
    $this->answer = $answer;

    ($this->check)()->assertStatus($status)->assertJsonStructure(['message']);

    expect(($this->stored)())->toEqual((object) ['tin_status' => $before, 'tin_checked_at' => '2026-12-01 00:00:00']);
})->with(['not_checked', 'valid', 'invalid'])->with([
    'timeout' => [fn () => Http::failedConnection(), 502],
    'busy' => [fn () => Http::response(status: 429), 429],
    'broken' => [fn () => Http::response(status: 500), 502],
    'down' => [fn () => Http::response(status: 503), 502],
    'forbidden' => [fn () => Http::response(status: 403), 502],
    'redirect' => [fn () => Http::response(status: 302, headers: ['Location' => 'https://elsewhere.test']), 502],
    'token refused twice' => [fn () => Http::response(status: 401), 502],
]);

test('a login that fails changes nothing', function (Closure $login, int $status) {
    ($this->remember)(TinStatus::Valid);
    $this->login = $login;

    ($this->check)()->assertStatus($status)->assertJsonStructure(['message']);

    expect(($this->stored)()->tin_status)->toBe('valid')->and(($this->asked)())->toBe(0);
})->with([
    'refused' => [fn () => Http::response(['error' => 'invalid_client'], 400), 409],
    'down' => [fn () => Http::response(status: 503), 502],
]);

test('a refused token is replaced once', function () {
    $this->answer = fn () => Http::response(status: ($this->asked)() === 0 ? 401 : 200);

    ($this->check)()->assertOk()->assertJsonPath('data.tin_status', 'valid');

    expect(($this->asked)())->toBe(2);
});

test('LHDN is asked at most 12 times a minute for one client ID, whoever asks', function () {
    // Another company can use the same client ID, for example a branch.
    $branch = Company::factory()->create();
    $this->user->companies()->attach($branch, ['role' => CompanyRole::Owner]);
    currentCompany()->runFor($branch, fn () => MyInvoisConnection::factory()->create(['client_id' => $this->connection->client_id]));
    $other = customerIn($branch, CUSTOMER_DETAILS);
    foreach (range(1, 12) as $ignored) {
        ($this->check)()->assertOk();
    }

    ($this->check)()->assertTooManyRequests()->assertHeader('Retry-After', '60');
    $this->postJson("/api/companies/{$branch->id}/customers/{$other->id}/check-tin")->assertTooManyRequests();

    expect(($this->asked)())->toBe(12);
    $this->travel(61)->seconds();
    ($this->check)()->assertOk();
});

test('another client ID has its own limit', function () {
    $second = Company::factory()->create();
    $this->user->companies()->attach($second, ['role' => CompanyRole::Owner]);
    currentCompany()->runFor($second, fn () => MyInvoisConnection::factory()->create());
    $other = customerIn($second, CUSTOMER_DETAILS);
    foreach (range(1, 13) as $ignored) {
        ($this->check)();
    }

    $this->postJson("/api/companies/{$second->id}/customers/{$other->id}/check-tin")->assertOk();
});

test('nobody asks again before the time that LHDN gave', function (string $retryAfter, int $seconds) {
    $this->answer = fn () => Http::response(status: 429, headers: ['Retry-After' => $retryAfter]);
    ($this->check)()->assertTooManyRequests()->assertHeader('Retry-After', (string) $seconds);
    $this->answer = fn () => Http::response();

    $this->travel($seconds - 1)->seconds();
    ($this->check)()->assertTooManyRequests()->assertHeader('Retry-After', '1');
    expect(($this->asked)())->toBe(1);

    $this->travel(1)->seconds();
    ($this->check)()->assertOk();
})->with([
    'seconds' => ['300', 300],
    'a date' => ['Sun, 27 Dec 2026 02:03:00 GMT', 180],
    'nothing usable' => ['soon', 60],
    'too short' => ['5', 60],
    'more than a day' => ['86401', 60],
    'negative' => ['-300', 60],
    'no header' => ['', 60],
]);

test('a late answer is thrown away when the details changed meanwhile', function (array $change, int $status) {
    $this->answer = function () use ($change, $status) {
        ($this->editMeanwhile)($change);

        return Http::response(status: $status);
    };

    ($this->check)()->assertOk()->assertJsonPath('data.tin_status', 'not_checked');

    expect(($this->stored)())->toEqual((object) ['tin_status' => 'not_checked', 'tin_checked_at' => null]);
})->with([
    'TIN' => [['tin' => 'C9999999990']],
    'ID type' => [['id_type' => 'PASSPORT', 'id_value' => BUYER_BRN]],
    'ID value' => [['id_value' => '201901234568']],
])->with([200, 404]);

test('an answer still counts when something else changed meanwhile', function () {
    $this->answer = function () {
        ($this->editMeanwhile)(['city' => 'Taiping']);

        return Http::response();
    };

    ($this->check)()->assertOk()->assertJsonPath('data.tin_status', 'valid')->assertJsonPath('data.city', 'Taiping');
});

test('changing the TIN or the ID makes the result unknown again', function (array $change) {
    ($this->remember)(TinStatus::Valid);

    $this->putJson("{$this->url}/{$this->customer->id}", ($this->fields)($change))->assertOk()
        ->assertJsonPath('data.tin_status', 'not_checked')->assertJsonPath('data.tin_checked_at', null);

    expect(($this->stored)())->toEqual((object) ['tin_status' => 'not_checked', 'tin_checked_at' => null]);
})->with([
    'TIN' => [['tin' => 'C9999999990']],
    'ID type' => [['id_type' => 'PASSPORT']],
    'ID value' => [['id_value' => '201901234568']],
    'nothing left' => [['tin' => null, 'id_type' => null, 'id_value' => null]],
]);

test('changing anything else keeps the result', function () {
    // While a key is replaced, Laravel sees every encrypted value as changed.
    app('encrypter')->previousKeys([random_bytes(32)]);
    ($this->remember)(TinStatus::Valid);

    $this->putJson("{$this->url}/{$this->customer->id}", ($this->fields)(['name' => 'New name', 'phone' => '+60111111111']))
        ->assertOk()->assertJsonPath('data.tin_status', 'valid');

    expect(($this->stored)()->tin_checked_at)->toBe('2026-12-01 00:00:00');
});

test('a result that arrives while the TIN is being changed does not stay for the new TIN', function () {
    // The check finishes after the request read the customer, and before it saves.
    $isFirst = true;
    Event::listen('eloquent.retrieved: '.Customer::class, function () use (&$isFirst): void {
        if ($isFirst) {
            $isFirst = false;
            ($this->remember)(TinStatus::Valid);
        }
    });

    $this->putJson("{$this->url}/{$this->customer->id}", ($this->fields)(['tin' => 'C9999999990']))->assertOk();

    expect(($this->stored)())->toEqual((object) ['tin_status' => 'not_checked', 'tin_checked_at' => null]);
});

test('LHDN is not asked when there is nothing to check', function (array $details, string $message) {
    $customer = customerIn($this->company, ($this->fields)($details));

    ($this->check)($customer)->assertConflict()->assertJsonPath('message', $message);
    $this->getJson("{$this->url}/{$customer->id}")->assertJsonPath('data.tin_check_obstacle', $message);

    expect(($this->asked)())->toBe(0);
})->with([
    'no TIN' => [['tin' => null], 'Add the TIN, the ID type and the ID value of this customer first.'],
    'no ID' => [['id_type' => null, 'id_value' => null], 'Add the TIN, the ID type and the ID value of this customer first.'],
    'general public' => [['is_general_public' => true], 'LHDN does not check the TIN of the general public.'],
    'General TIN' => [['tin' => 'EI00000000020', 'id_type' => 'PASSPORT', 'id_value' => 'A12345678'], 'This is a General TIN, which many buyers share, so LHDN cannot check it.'],
]);

test('a TIN that only starts like a General TIN is checked', function () {
    $customer = customerIn($this->company, ($this->fields)(['tin' => 'EI00000000050']));

    ($this->check)($customer)->assertOk()->assertJsonPath('data.tin_status', 'valid');
});

test('a General TIN is only for its own kind of buyer', function (string $tin, string $idType, string $id, string $country, ?string $advice) {
    $customer = customerIn($this->company, ($this->fields)([
        'tin' => $tin, 'id_type' => $idType, 'id_value' => $id, 'country_code' => $country,
    ]));

    $shown = $this->getJson("{$this->url}/{$customer->id}")->assertOk()->json('data.tin_advice');

    $advice === null ? expect($shown)->toBeNull() : expect($shown)->toContain($advice);
})->with([
    'individual with MyKad' => ['EI00000000010', 'NRIC', '900101015555', 'MYS', null],
    'individual with MyTentera' => ['EI00000000010', 'ARMY', '551587706543', 'MYS', null],
    'business as an individual' => ['EI00000000010', 'BRN', BUYER_BRN, 'MYS', 'MyKad or MyTentera'],
    'passport as an individual' => ['EI00000000010', 'PASSPORT', 'A12345678', 'SGP', 'MyKad or MyTentera'],
    'foreigner with a passport' => ['EI00000000020', 'PASSPORT', 'A12345678', 'MYS', null],
    'foreign business' => ['EI00000000020', 'BRN', '53000000A', 'SGP', null],
    'Malaysian business as foreign' => ['EI00000000020', 'BRN', BUYER_BRN, 'MYS', 'foreign buyers'],
    'MyKad as foreign' => ['EI00000000020', 'NRIC', '900101015555', 'SGP', 'foreign buyers'],
    'supplier' => ['EI00000000030', 'BRN', '53000000A', 'SGP', 'foreign suppliers'],
    'government' => ['EI00000000040', 'BRN', 'NA', 'MYS', null],
    'government with a BRN' => ['EI00000000040', 'BRN', BUYER_BRN, 'MYS', 'government'],
]);

test('without a connection LHDN cannot be asked', function () {
    currentCompany()->runFor($this->company, fn () => $this->connection->delete());

    ($this->check)()->assertConflict()->assertJsonPath('message', 'Connect this company to MyInvois first.');
    $this->getJson("{$this->url}/{$this->customer->id}")->assertJsonPath('data.tin_check_obstacle', 'Connect this company to MyInvois first.');
});

test('T-24: the TIN of a customer of another company cannot be checked', function () {
    $other = customerIn(Company::factory()->create(), CUSTOMER_DETAILS);

    ($this->check)($other)->assertNotFound();

    expect(($this->asked)())->toBe(0);
});

test('the TIN and the ID reach no log and no error', function (Closure $answer) {
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message->message.' '.($message->context['exception'] ?? '').json_encode($message->context);
    });
    config(['app.debug' => true]);
    $this->answer = $answer;

    $response = ($this->check)();

    expect($response->status())->toBeGreaterThanOrEqual(400)->and(($this->asked)())->toBe(1);
    foreach ([...$logged, (string) $response->getContent()] as $text) {
        expect($text)->not->toContain(BUYER_TIN)->not->toContain(BUYER_BRN);
    }
})->with([
    'timeout' => [fn (Request $request) => Http::failedConnection("cURL error 28: Timed out for {$request->url()}")],
    'broken' => [fn (Request $request) => Http::response("Failed: {$request->url()}", 500)],
    'refused' => [fn (Request $request) => Http::response(['error' => ['message' => "Bad {$request->url()}"]], 400)],
    'busy' => [fn (Request $request) => Http::response("Busy: {$request->url()}", 429)],
]);

test('an error of the database does not repeat the details of a customer', function () {
    // Too long for its column, which the form would refuse before.
    $save = fn () => customerIn($this->company, ($this->fields)(['name' => str_repeat('a', 301)]));

    expect($save)->toThrow(function (QueryException $exception): void {
        expect($exception->getMessage())->toContain('Data too long')->not->toContain(BUYER_TIN);
    });
});
