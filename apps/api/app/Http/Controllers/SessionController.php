<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class SessionController extends Controller
{
    private const GUARD = 'web';

    public function store(LoginRequest $request): Response
    {
        // Sanctum only starts a session for requests that come from the app itself.
        abort_unless($request->hasSession(), Response::HTTP_BAD_REQUEST, 'Log in from the app itself.');
        $guard = $this->guard();

        // It takes the same time whether or not the email exists, and it gives the session a new ID.
        if (! $guard->attempt($request->credentials())) {
            throw ValidationException::withMessages(['email' => 'The email or the password is not correct.']);
        }

        /** @var User $user */
        $user = $guard->user();
        // Sanctum ends sessions that were made with an older password, but would only note the password at the next request.
        $request->session()->put('password_hash_'.self::GUARD, $guard->hashPasswordForCookie($user->getAuthPassword()));

        return response()->noContent();
    }

    public function destroy(Request $request): Response
    {
        $this->guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    private function guard(): SessionGuard
    {
        /** @var Guard $guard its class depends on AUTH_DRIVER, but PHPStan would only know the one that is set now */
        $guard = Auth::guard(self::GUARD);
        abort_unless($guard instanceof SessionGuard, Response::HTTP_CONFLICT, 'There is no login while AUTH_DRIVER is dev.');

        return $guard;
    }
}
