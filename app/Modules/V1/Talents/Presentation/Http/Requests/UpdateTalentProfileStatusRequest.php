<?php

namespace App\Modules\V1\Talents\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTalentProfileStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'is_profile_active' => ['required', 'boolean'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'is_profile_active' => [
                'description' => 'Whether the talent profile can be evaluated and shown in the marketplace.',
                'example' => false,
            ],
        ];
    }
}
