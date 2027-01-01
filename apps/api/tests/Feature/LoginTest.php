<?php

use App\Auth\DevelopmentActor;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

const WRONG_LOGIN = 'The email or the password is not correct.';

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->user = User::factory()->create(['email' => 'aminah@example.test', 'password' => 'correct-password']);
    $this->user->companies()->attach($this->company, ['role' => CompanyRole::Owner]);
});

test('a user logs in, opens their company and logs out', function () {
    $session = sessionOf(logIn('aminah@example.test', 'correct-password')->assertNoContent());

    asBrowser($session)->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.user.email', 'aminah@example.test');
    asBrowser($session)->getJson("/api/companies/{$this->company->id}")->assertOk();
    asBrowser($session)->postJson('/api/auth/logout')->assertNoContent();

    // The old cookie, as someone who copied it would send it.
    asBrowser($session)->getJson('/api/auth/me')->assertUnauthorized();
});

test('the session gets a new ID at login, so that nobody can prepare one for the user', function () {
    $before = sessionOf(asBrowser()->getJson('/api/auth/me')->assertUnauthorized());

    $after = sessionOf(logIn('aminah@example.test', 'correct-password', $before)->assertNoContent());

    expect($after)->not->toBe($before);
    asBrowser($before)->getJson('/api/auth/me')->assertUnauthorized();
});

test('scripts cannot read the session cookie, and other sites cannot send it along', function () {
    $cookie = logIn('aminah@example.test', 'correct-password')->getCookie(config('session.cookie'));

    expect($cookie?->isHttpOnly())->toBeTrue()
        ->and($cookie?->getSameSite())->toBe('lax');
});

test('a wrong password and an unknown email get the same answer', function () {
    config(['app.debug' => false]);

    $wrongPassword = logIn('aminah@example.test', 'wrong-password');
    $unknownEmail = logIn('nobody@example.test', 'wrong-password');

    $wrongPassword->assertUnprocessable()->assertJsonPath('errors.email.0', WRONG_LOGIN);
    expect($unknownEmail->status())->toBe($wrongPassword->status())
        ->and($unknownEmail->getContent())->toBe($wrongPassword->getContent());
});

test('a refused login takes the same time whether or not the email exists', function () {
    // The real cost, because the tests use a lower one, which hides the difference.
    DB::table('users')->update(['password' => password_hash('correct-password', PASSWORD_BCRYPT, ['cost' => 12])]);
    $milliseconds = function (string $email): float {
        $start = hrtime(true);
        logIn($email, 'wrong-password')->assertUnprocessable();

        return (hrtime(true) - $start) / 1_000_000;
    };
    $milliseconds('warm-up@example.test');

    $shortest = config()->integer('auth.timebox_duration') / 1000;

    expect($milliseconds('aminah@example.test'))->toBeGreaterThanOrEqual($shortest)->toBeLessThan($shortest + 150)
        ->and($milliseconds('nobody@example.test'))->toBeGreaterThanOrEqual($shortest)->toBeLessThan($shortest + 150);
});

test('login checks its input', function (array $body, string $field) {
    asBrowser()->postJson('/api/auth/login', $body)->assertUnprocessable()->assertJsonValidationErrorFor($field);
})->with([
    'no email' => [['password' => 'correct-password'], 'email'],
    'a list as email' => [['email' => ['aminah@example.test'], 'password' => 'correct-password'], 'email'],
    'no password' => [['email' => 'aminah@example.test'], 'password'],
    'an unknown field' => [['email' => 'aminah@example.test', 'password' => 'correct-password', 'role' => 'owner'], 'role'],
]);

test('the sixth try in a minute for one email is refused, even with the right password', function () {
    foreach (range(1, 5) as $ignored) {
        logIn('aminah@example.test', 'wrong-password')->assertUnprocessable();
    }

    logIn('AMINAH@example.test', 'correct-password')->assertTooManyRequests()->assertHeader('Retry-After');

    $this->travel(61)->seconds();
    logIn('aminah@example.test', 'correct-password')->assertNoContent();
});

test('the limits count each visitor behind the proxy apart', function () {
    $from = fn (string $address) => asBrowser()->withHeader('X-Forwarded-For', $address)
        ->postJson('/api/auth/login', ['email' => 'aminah@example.test', 'password' => 'wrong-password']);
    foreach (range(1, 5) as $ignored) {
        $from('203.0.113.1')->assertUnprocessable();
    }

    $from('203.0.113.1')->assertTooManyRequests();
    $from('203.0.113.2')->assertUnprocessable();
});

test('one address cannot try many accounts', function () {
    foreach (range(1, 30) as $number) {
        logIn("user{$number}@example.test", 'wrong-password')->assertUnprocessable();
    }

    logIn('aminah@example.test', 'correct-password')->assertTooManyRequests();
});

test('a login from outside the app is refused', function () {
    $this->postJson('/api/auth/login', ['email' => 'aminah@example.test', 'password' => 'correct-password'])
        ->assertBadRequest();
});

test('another site cannot log a visitor in or out', function (string $path) {
    $this->postJson($path, ['email' => 'aminah@example.test', 'password' => 'correct-password'], [
        'Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example',
    ])->assertForbidden();
})->with(['/api/auth/login', '/api/auth/logout']);

test('there is no login while the dev driver is on', function () {
    config(['auth.guards.web.driver' => DevelopmentActor::DRIVER]);

    logIn('aminah@example.test', 'correct-password')->assertConflict();
});

test('an owner may do everything in their own company and nothing in another', function () {
    $other = Company::factory()->create();
    $this->actingAs($this->user);

    $this->getJson("/api/companies/{$this->company->id}/customers")->assertOk();
    $this->getJson("/api/companies/{$other->id}/customers")->assertNotFound();
});

test('a member who is not an owner may do nothing yet', function () {
    DB::table('company_members')->update(['role' => 'viewer']);

    $this->actingAs($this->user)->getJson("/api/companies/{$this->company->id}/customers")->assertForbidden();
});

test('an owner cannot open Horizon, which shows the jobs of every company', function () {
    $this->actingAs($this->user)->get('/horizon')->assertForbidden();
    $this->actingAs($this->user)->get('/horizon/api/stats')->assertForbidden();
});
