<?php

namespace App\Jobs;

use App\Mail\PasswordResetLink;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Sends a link to set a new password, if the email has an account. Encrypted, so that neither the queue nor its log of failed
 * jobs shows the address.
 */
class SendPasswordResetLink implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(#[SensitiveParameter] private readonly string $email) {}

    /**
     * The first wait is longer than auth.passwords.users.throttle, or the next try would be refused without an error.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [90, 300];
    }

    public function handle(): void
    {
        try {
            Password::sendResetLink(['email' => $this->email], function (User $user, string $token): void {
                Mail::to($user)->send(new PasswordResetLink($user->email, $token));
            });
        } catch (Throwable $exception) {
            // Without the original, because a mail server can repeat the address in its answer.
            throw new RuntimeException('A link to set a new password could not be sent: '.$exception::class);
        }
    }
}
