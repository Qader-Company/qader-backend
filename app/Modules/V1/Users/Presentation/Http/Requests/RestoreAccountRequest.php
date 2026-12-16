<?php

namespace App\Modules\V1\Users\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RestoreAccountRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => strtolower(trim((string) $this->input('email'))),
            'otp' => is_scalar($this->input('otp'))
                ? (string) $this->input('otp')
                : $this->input('otp'),
        ]);
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'otp' => ['required', 'string', 'digits:6'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'email' => ['description' => 'Email of the deleted talent or client account.', 'example' => 'user@example.com'],
            'otp' => ['description' => 'Six-digit account restoration code.', 'example' => '123456'],
        ];
    }
}
