<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Foundation\Http\FormRequest;

#[FailOnUnknownFields]
class ConnectMyInvoisRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'client_id' => ['required', 'string', 'max:100'],
            'client_secret_1' => ['bail', 'required', 'string', 'max:500'],
            'client_secret_2' => ['bail', 'required', 'string', 'max:500', 'different:client_secret_1'],
        ];
    }

    /**
     * @return array{client_id: string, client_secret_1: string, client_secret_2: string}
     */
    public function details(): array
    {
        return [
            'client_id' => $this->string('client_id')->value(),
            'client_secret_1' => $this->string('client_secret_1')->value(),
            'client_secret_2' => $this->string('client_secret_2')->value(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['client_secret_2.different' => 'Enter the second client secret here, not the first one again.'];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['client_id' => 'client ID', 'client_secret_1' => 'client secret 1', 'client_secret_2' => 'client secret 2'];
    }
}
