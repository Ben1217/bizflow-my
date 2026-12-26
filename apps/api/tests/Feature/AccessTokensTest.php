<?php

use App\Models\Company;
use App\Models\MyInvoisConnection;
use App\MyInvois\AccessToken;
use App\MyInvois\AccessTokens;
use App\MyInvois\LoginRefusedException;
use App\MyInvois\MyInvoisUnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->freezeSecond();
    Http::preventStrayRequests();
    $this->company = Company::factory()->create();
    currentCompany()->set($this->company);
    $this->connection = MyInvoisConnection::factory()->create([
        'client_secret_1' => 'first-secret', 'client_secret_2' => 'second-secret', 'last_verified_at' => now()->subDay(),
    ]);
    $this->logins = 0;
    $this->lhdnAccepts = fn (int $expiresIn = 3600) => Http::fake(fn () => Http::response([
        'access_token' => 'token-'.++$this->logins, 'token_type' => 'Bearer', 'expires_in' => $expiresIn,
    ]));
    $this->token = fn (): string => app(AccessTokens::class)->of(MyInvoisConnection::query()->findOrFail($this->connection->id));
});

test('uses one token until shortly before LHDN lets it expire', function (int $expiresIn) {
    ($this->lhdnAccepts)($expiresIn);

    expect(($this->token)())->toBe('token-1')->and(($this->token)())->toBe('token-1');

    $this->travel($expiresIn - 121)->seconds();
    expect(($this->token)())->toBe('token-1');

    $this->travel(1)->seconds();
    expect(($this->token)())->toBe('token-2')->and($this->logins)->toBe(2);
})->with(['an hour, as now' => 3600, 'another lifetime' => 900]);

test('does not keep a token that is about to expire', function () {
    ($this->lhdnAccepts)(120);

    expect(($this->token)())->toBe('token-1')->and(($this->token)())->toBe('token-2');
});

test('keeps the token encrypted', function () {
    ($this->lhdnAccepts)();
    ($this->token)();

    $store = Cache::store('array')->getStore();
    $kept = json_encode((new ReflectionProperty($store, 'storage'))->getValue($store));
    expect($kept)->toContain('myinvois')->not->toContain('token-1');
});

test('uses the token of a login that ended while it waited for the lock', function () {
    ($this->lhdnAccepts)();
    $tokens = app(AccessTokens::class);
    $lock = Cache::store('array')->lock($tokens->lockName($this->connection), 30);
    $lock->get();
    Sleep::fake();
    Sleep::whenFakingSleep(function () use ($lock, $tokens): void {
        $tokens->remember($this->connection, new AccessToken('token-of-the-other', 3600));
        $lock->release();
    });

    expect(($this->token)())->toBe('token-of-the-other')->and($this->logins)->toBe(0);
});

test('gives up when another login never ends', function () {
    ($this->lhdnAccepts)();
    Cache::store('array')->lock(app(AccessTokens::class)->lockName($this->connection), 300)->get();
    Sleep::fake(syncWithCarbon: true);

    expect(fn () => ($this->token)())->toThrow(MyInvoisUnavailableException::class)->and($this->logins)->toBe(0);
});

test('falls back to the second secret only when LHDN refuses the first', function () {
    Log::spy();
    Http::fake(fn (Request $request) => $request['client_secret'] === 'first-secret'
        ? Http::response(['error' => 'invalid_client'], 400)
        : Http::response(['access_token' => 'token', 'token_type' => 'Bearer', 'expires_in' => 3600]));

    expect(($this->token)())->toBe('token');
    Http::assertSentCount(2);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => ! str_contains($message.json_encode($context), 'first-secret'));
});

test('does not spend the second secret when LHDN is down', function () {
    Http::fake(fn () => Http::response('Down', 503));

    expect(fn () => ($this->token)())->toThrow(MyInvoisUnavailableException::class);
    Http::assertSentCount(1);
});

test('says so when LHDN refuses both, and frees the lock', function () {
    Http::fake(fn () => Http::response(['error' => 'invalid_client'], 400));

    expect(fn () => ($this->token)())->toThrow(LoginRefusedException::class)
        ->and(Cache::store('array')->lock(app(AccessTokens::class)->lockName($this->connection), 5)->get())->toBeTrue();
});

test('notes when LHDN last accepted the details', function () {
    ($this->lhdnAccepts)();
    ($this->token)();

    expect($this->connection->fresh()->last_verified_at->equalTo(now()))->toBeTrue();
});

test('never sends secrets over an open connection in production', function () {
    ($this->lhdnAccepts)();
    config(['myinvois.identity_url' => 'http://identity.myinvois.test']);
    $this->app['env'] = 'production';

    expect(fn () => ($this->token)())->toThrow(LogicException::class);
    Http::assertNothingSent();
});

test('says so when no server is set', function () {
    config(['myinvois.identity_url' => null]);

    ($this->token)();
})->throws(LogicException::class);
