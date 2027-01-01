<?php

use App\Jobs\SendPasswordResetLink;
use App\Mail\PasswordResetLink;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const DEAD_LINK = 'This link no longer works. Ask for a new one.';

beforeEach(function () {
    Mail::fake();
    $this->user = User::factory()->create(['email' => 'aminah@example.test', 'password' => 'old-password']);
});

function askForLink(string $email = 'aminah@example.test'): TestResponse
{
    return asBrowser()->postJson('/api/auth/forgot-password', ['email' => $email]);
}

/**
 * @return array{email: string, token: string} what the link in the last email has
 */
function mailedLink(): array
{
    $mail = Mail::sent(PasswordResetLink::class)->last();
    preg_match('~^(\S+)/reset-password#(\S+)$~m', $mail->render(), $match);
    parse_str($match[2], $link);

    expect($match[1])->toBe(config('app.url'));

    return $link;
}

/**
 * @param  array<string, mixed>  $changes
 */
function resetPassword(array $link, array $changes = []): TestResponse
{
    return asBrowser()->postJson('/api/auth/reset-password', [
        ...$link, 'password' => 'new-password', 'password_confirmation' => 'new-password', ...$changes,
    ]);
}

test('a user sets a new password with the link from the email', function () {
    askForLink()->assertNoContent();
    Mail::assertSent(PasswordResetLink::class, 'aminah@example.test');

    resetPassword(mailedLink())->assertNoContent();

    logIn('aminah@example.test', 'old-password')->assertUnprocessable();
    logIn('aminah@example.test', 'new-password')->assertNoContent();
});

test('a link works once', function () {
    askForLink();
    $link = mailedLink();
    resetPassword($link)->assertNoContent();

    resetPassword($link, ['password' => 'third-password', 'password_confirmation' => 'third-password'])
        ->assertUnprocessable()->assertJsonPath('errors.token.0', DEAD_LINK);

    expect(Hash::check('new-password', $this->user->fresh()->password))->toBeTrue();
});

test('a link stops working after an hour', function () {
    askForLink();
    $link = mailedLink();
    $this->travel(61)->minutes();

    resetPassword($link)->assertUnprocessable()->assertJsonPath('errors.token.0', DEAD_LINK);
});

test('a link only works for its own account, and an unknown email gets the same answer', function () {
    config(['app.debug' => false]);
    User::factory()->create(['email' => 'other@example.test']);
    askForLink();
    $link = mailedLink();

    $other = resetPassword([...$link, 'email' => 'other@example.test'])->assertUnprocessable();
    $unknown = resetPassword([...$link, 'email' => 'nobody@example.test'])->assertUnprocessable();

    expect($unknown->getContent())->toBe($other->getContent());
});

test('a new password signs out every session of the user', function () {
    $session = sessionOf(logIn('aminah@example.test', 'old-password')->assertNoContent());

    askForLink();
    resetPassword(mailedLink())->assertNoContent();

    asBrowser($session)->getJson('/api/auth/me')->assertUnauthorized();
});

test('the new password needs ten characters, typed twice', function (array $changes) {
    askForLink();

    resetPassword(mailedLink(), $changes)->assertUnprocessable()->assertJsonValidationErrorFor('password');

    expect(Hash::check('old-password', $this->user->fresh()->password))->toBeTrue();
})->with([
    'nine characters' => [['password' => 'ninechars', 'password_confirmation' => 'ninechars']],
    'not the same' => [['password_confirmation' => 'other-password']],
]);

test('asking for a link does not tell whether the account exists', function () {
    $known = askForLink();
    $unknown = askForLink('nobody@example.test');

    expect($unknown->status())->toBe($known->status())
        ->and($unknown->getContent())->toBe($known->getContent());
    Mail::assertSentCount(1);
});

test('both cases do the same work during the request, so the time tells nothing either', function () {
    Queue::fake();

    askForLink();
    askForLink('nobody@example.test');

    Queue::assertPushed(SendPasswordResetLink::class, 2);
    expect(DB::table('password_reset_tokens')->count())->toBe(0);
});

test('the queue cannot show the email address', function () {
    expect(new SendPasswordResetLink('aminah@example.test'))->toBeInstanceOf(ShouldBeEncrypted::class);
});

test('the database has no usable token', function () {
    askForLink();

    expect(DB::table('password_reset_tokens')->value('token'))->not->toBe(mailedLink()['token']);
});

test('a second try of the job waits until the app may send another link', function () {
    expect(min((new SendPasswordResetLink('aminah@example.test'))->backoff()))
        ->toBeGreaterThan(config('auth.passwords.users.throttle'));
});

test('a mail server that fails does not put the address in the error', function () {
    Mail::shouldReceive('to')->andThrow(new RuntimeException('550 aminah@example.test refused'));

    expect(fn () => (new SendPasswordResetLink('aminah@example.test'))->handle())
        ->toThrow(fn (RuntimeException $exception) => expect($exception->getMessage())->not->toContain('aminah')
            ->and($exception->getPrevious())->toBeNull());
});

test('the user is told when no email can be sent now, whether or not the account exists', function (string $email) {
    Queue::shouldReceive('connection')->andThrow(new RedisException('getaddrinfo for secret-host failed'));

    askForLink($email)->assertServiceUnavailable()
        ->assertJsonPath('message', 'The app cannot send emails right now. Try again in a few minutes.');
})->with(['aminah@example.test', 'nobody@example.test']);

test('links and resets are limited', function () {
    foreach (range(1, 3) as $ignored) {
        askForLink()->assertNoContent();
    }
    askForLink()->assertTooManyRequests();

    foreach (range(1, 10) as $ignored) {
        resetPassword(['email' => 'aminah@example.test', 'token' => 'guess'])->assertUnprocessable();
    }
    resetPassword(['email' => 'aminah@example.test', 'token' => 'guess'])->assertTooManyRequests();
});
