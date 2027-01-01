<?php

namespace App\Http\Controllers;

use App\Http\Requests\ForgotPasswordRequest;
use App\Http\Requests\ResetPasswordRequest;
use App\Jobs\SendPasswordResetLink;
use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PasswordResetController extends Controller
{
    /**
     * Answers the same for every email, so that nobody can find out who has an account. The job looks for the account.
     */
    public function sendLink(ForgotPasswordRequest $request): Response
    {
        try {
            SendPasswordResetLink::dispatch($request->string('email')->toString());
        } catch (Throwable $exception) {
            report($exception);
            abort(Response::HTTP_SERVICE_UNAVAILABLE, 'The app cannot send emails right now. Try again in a few minutes.');
        }

        return response()->noContent();
    }

    public function reset(ResetPasswordRequest $request): Response
    {
        // The new password also ends every open session of the user, see SessionController.
        $status = Password::reset($request->reset(), function (User $user, string $password): void {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
        });

        // One message for a wrong link and for an unknown email.
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['token' => 'This link no longer works. Ask for a new one.']);
        }

        return response()->noContent();
    }
}
