<?php

namespace App\Modules\V1\Users\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DeleteAccountRequest extends FormRequest
{
    public function rules(): array
    {
        return ['confirmation' => ['required', 'accepted']];
    }

    public function bodyParameters(): array
    {
        return ['confirmation' => ['description' => 'Explicitly confirms the account deletion request.', 'example' => true]];
    }
}
