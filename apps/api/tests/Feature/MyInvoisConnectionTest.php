<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\Models\User;
use App\MyInvois\AccessTokens;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const LOGIN_URL = 'https://identity.myinvois.test/connect/token';

const CREDENTIALS = ['client_id' => 'client-id-abcd', 'client_secret_1' => 'first-secret', 'client_secret_2' => 'second-secret'];

beforeEach(function () {
    $this->travelTo('2026-12-27 02:00:00');
    Http::preventStrayRequests();
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);
    $this->company = Company::factory()->create();
    $this->otherCompany = Company::factory()->create();
    $this->user = User::factory()->create(['email' => DevelopmentActor::EMAIL]);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
    $this->url = "/api/companies/{$this->company->id}/myinvois-connection";

    // Accepts every secret except these.
    $this->lhdnRefuses = fn (string ...$secrets) => Http::fake([LOGIN_URL => fn (Request $request) => in_array($request['client_secret'], $secrets, true)
        ? Http::response(['error' => 'invalid_client'], 400)
        : Http::response(['access_token' => "token-of-{$request['client_secret']}", 'token_type' => 'Bearer', 'expires_in' => 3600])]);
    $this->connect = fn (array $changes = []): TestResponse => $this->putJson($this->url, [...CREDENTIALS, ...$changes]);
    $this->keptTokens = function (): int {
        $store = Cache::store('array')->getStore();

        return collect((new ReflectionProperty($store, 'storage'))->getValue($store))
            ->filter(fn (mixed $value, string $key): bool => str_contains($key, 'myinvois:token'))->count();
    };
    $this->row = fn (): ?stdClass => DB::table('myinvois_connections')->where('company_id', $this->company->id)->first();
});

test('the development server passes on the address of LHDN from compose.yaml', function () {
    expect(ServeCommand::$passthroughVariables)->toContain('MYINVOIS_IDENTITY_URL', 'MYINVOIS_API_URL', 'MYINVOIS_PORTAL_URL');
});

test('a new company is not connected', function () {
    $this->getJson($this->url)->assertOk()->assertExactJson(['data' => null]);
});

test('connects a company once LHDN accepts both secrets', function () {
    ($this->lhdnRefuses)();

    $shown = ['data' => ['client_id_ending' => 'abcd', 'last_verified_at' => '2026-12-27T02:00:00.000000Z']];
    ($this->connect)()->assertCreated()->assertExactJson($shown);
    $this->getJson($this->url)->assertOk()->assertExactJson($shown);

    Http::assertSentCount(2);
    foreach (['first-secret', 'second-secret'] as $secret) {
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->isForm() && $request->data() === [
            'client_id' => 'client-id-abcd', 'client_secret' => $secret, 'grant_type' => 'client_credentials', 'scope' => 'InvoicingAPI',
        ]);
    }
});

test('encrypts each secret by itself, and never gives one back', function () {
    ($this->lhdnRefuses)();
    $answer = ($this->connect)()->getContent().$this->getJson($this->url)->getContent();

    $row = ($this->row)();
    expect(json_encode($row))->not->toContain('first-secret', 'second-secret')
        ->and($row->client_secret_1)->not->toBe($row->client_secret_2)
        ->and(decrypt($row->client_secret_1, false))->toBe('first-secret')
        ->and(decrypt($row->client_secret_2, false))->toBe('second-secret')
        ->and($answer)->not->toContain('first-secret', 'second-secret', 'client-id', 'token-of')
        ->and(currentCompany()->runFor($this->company, fn () => MyInvoisConnection::query()->sole()->toJson()))->not->toContain('secret');
});

test('says which details LHDN refused, and saves nothing', function (array $refused, array $errors) {
    ($this->lhdnRefuses)(...$refused);

    ($this->connect)()->assertUnprocessable()->assertJsonPath('errors', $errors);

    expect(($this->row)())->toBeNull()->and(DB::table('audit_logs')->count())->toBe(0);
})->with([
    'the first' => [['first-secret'], ['client_secret_1' => ['LHDN did not accept this client secret.']]],
    'the second' => [['second-secret'], ['client_secret_2' => ['LHDN did not accept this client secret.']]],
    'both' => [['first-secret', 'second-secret'], ['client_id' => ['LHDN did not accept this client ID with these client secrets.']]],
]);

test('saves nothing and says so when LHDN gives no useful answer', function (Closure $answer) {
    Log::spy();
    Http::fake([LOGIN_URL => $answer]);

    ($this->connect)()->assertStatus(502)
        ->assertJsonPath('message', 'LHDN could not be reached, so nothing was saved. Try again later.');

    expect(($this->row)())->toBeNull();
})->with([
    'no connection' => [fn () => Http::failedConnection()],
    'an error' => [fn () => Http::response('Down', 500)],
    'too many logins' => [fn () => Http::response(['error' => 'x'], 429, ['Retry-After' => '30'])],
    'another mistake than the details' => [fn () => Http::response(['error' => 'invalid_scope'], 400)],
    'a redirect, which could take the secrets elsewhere' => [fn () => Http::response('', 307, ['Location' => 'https://elsewhere.test'])],
    'no token' => [fn () => Http::response(['token_type' => 'Bearer', 'expires_in' => 3600])],
    'no lifetime' => [fn () => Http::response(['access_token' => 'x', 'token_type' => 'Bearer'])],
]);

test('failed new details leave the old connection as it was', function () {
    ($this->lhdnRefuses)('wrong');
    ($this->connect)()->assertCreated();
    $before = ($this->row)();

    ($this->connect)(['client_secret_1' => 'wrong'])->assertUnprocessable();

    expect(($this->row)())->toEqual($before);
});

test('replaces the details, and stops using the token of the old ones', function () {
    ($this->lhdnRefuses)();
    ($this->connect)()->assertCreated();
    $id = ($this->row)()->id;

    ($this->connect)(['client_id' => 'client-id-wxyz', 'client_secret_1' => 'new-secret'])->assertOk()
        ->assertJsonPath('data.client_id_ending', 'wxyz');

    $this->assertDatabaseCount('myinvois_connections', 1);
    $token = currentCompany()->runFor($this->company, fn () => app(AccessTokens::class)->of(MyInvoisConnection::query()->sole()));
    Http::assertSentCount(4);
    expect(($this->row)()->id)->toBe($id)->and($token)->toBe('token-of-new-secret')->and(($this->keptTokens)())->toBe(1);
});

test('the login that checks the details is not repeated for the first token', function () {
    ($this->lhdnRefuses)();
    ($this->connect)()->assertCreated();

    currentCompany()->runFor($this->company, fn () => app(AccessTokens::class)->of(MyInvoisConnection::query()->sole()));

    Http::assertSentCount(2);
});

test('disconnects, also when it already is', function () {
    ($this->lhdnRefuses)();
    ($this->connect)()->assertCreated();

    $this->deleteJson($this->url)->assertNoContent();
    $this->deleteJson($this->url)->assertNoContent();

    $this->getJson($this->url)->assertExactJson(['data' => null]);
    expect(DB::table('audit_logs')->where('action', 'disconnected')->count())->toBe(1)->and(($this->keptTokens)())->toBe(0);
});

test('logs who connected and disconnected, without the details', function () {
    ($this->lhdnRefuses)();
    ($this->connect)()->assertCreated();
    $id = ($this->row)()->id;
    $this->deleteJson($this->url)->assertNoContent();

    $logs = DB::table('audit_logs')->orderBy('created_at')->orderBy('id')->get(['action', 'user_id', 'subject_type', 'subject_id', 'details']);
    expect($logs->map(fn (stdClass $log): array => (array) $log)->all())->toBe(array_map(fn (string $action): array => [
        'action' => $action, 'user_id' => $this->user->id, 'subject_type' => 'myinvois_connection', 'subject_id' => $id, 'details' => null,
    ], ['connected', 'disconnected']));
});

test('refuses wrong input without asking LHDN', function (array $changes, string $field) {
    Http::fake();

    ($this->connect)($changes)->assertUnprocessable()->assertJsonValidationErrors($field);

    Http::assertNothingSent();
})->with([
    'no client ID' => [['client_id' => ''], 'client_id'],
    'a long client ID' => [['client_id' => str_repeat('a', 101)], 'client_id'],
    'no first secret' => [['client_secret_1' => null], 'client_secret_1'],
    'no second secret' => [['client_secret_2' => null], 'client_secret_2'],
    'the same secret twice' => [['client_secret_2' => 'first-secret'], 'client_secret_2'],
    'a list' => [['client_secret_1' => ['a']], 'client_secret_1'],
    'a long secret' => [['client_secret_1' => str_repeat('a', 501)], 'client_secret_1'],
    'an unknown field' => [['company_id' => 'x'], 'company_id'],
]);

test('limits how often details can be tried, because LHDN limits logins too', function () {
    ($this->lhdnRefuses)('first-secret');
    foreach (range(1, 5) as $attempt) {
        ($this->connect)()->assertUnprocessable();
    }

    ($this->connect)()->assertTooManyRequests();
    Http::assertSentCount(10);
});

test('T-24: the connection of another company is neither shown nor changed', function () {
    ($this->lhdnRefuses)();
    $other = currentCompany()->runFor($this->otherCompany, fn () => MyInvoisConnection::factory()->create());

    $this->getJson($this->url)->assertExactJson(['data' => null]);
    $this->deleteJson($this->url)->assertNoContent();
    ($this->connect)()->assertCreated();

    expect(DB::table('myinvois_connections')->where('id', $other->id)->value('client_id'))->toBe($other->client_id);
    $this->assertDatabaseCount('myinvois_connections', 2);
});
