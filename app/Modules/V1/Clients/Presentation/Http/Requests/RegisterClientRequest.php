<?php

namespace App\Modules\V1\Clients\Presentation\Http\Requests;

use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => [
                'required', 'email', 'max:255',
                Rule::unique('users', 'email')->where('type', PortalTypeEnum::CLIENT->value),
            ],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'phone_country_code' => ['sometimes', 'required', 'string', 'max:8', 'regex:/^\+[1-9]\d{0,3}$/'],
            'phone_number' => ['sometimes', 'required', 'string', 'max:20', 'regex:/^[0-9][0-9\s()-]{5,19}$/'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'first_name' => ['description' => 'Client first name.', 'example' => 'Ahmed'],
            'last_name' => ['description' => 'Client last name.', 'example' => 'Wael'],
            'email' => ['description' => 'Client email address.', 'example' => 'client@example.com'],
            'password' => ['description' => 'Account password.', 'example' => 'Password123!'],
            'password_confirmation' => ['description' => 'Password confirmation.', 'example' => 'Password123!'],
            'phone_country_code' => ['description' => 'Optional international dialing code. Send it together with phone_number.', 'example' => '+20'],
            'phone_number' => ['description' => 'Optional phone number without the country code. Send it together with phone_country_code.', 'example' => '1001234567'],
        ];
    }
}
