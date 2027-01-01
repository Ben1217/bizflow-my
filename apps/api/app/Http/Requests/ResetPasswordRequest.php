<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

#[FailOnUnknownFields]
class ResetPasswordRequest extends FormRequest
{
    // The page apps/web/app/pages/reset-password.vue names the same number.
    private const MIN_PASSWORD_LENGTH = 10;

    /**
     * @return array<string, list<string|Password>>
     */
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'string', 'email', 'max:255'],
            'token' => ['bail', 'required', 'string', 'max:255'],
            'password' => ['bail', 'required', 'string', 'max:255', 'confirmed', Password::min(self::MIN_PASSWORD_LENGTH)],
            'password_confirmation' => ['required', 'string'],
        ];
    }

    /**
     * @return array{email: string, token: string, password: string}
     */
    public function reset(): array
    {
        /** @var array{email: string, token: string, password: string} $input the rules above guarantee this shape */
        $input = $this->safe(['email', 'token', 'password']);

        return $input;
    }
}
