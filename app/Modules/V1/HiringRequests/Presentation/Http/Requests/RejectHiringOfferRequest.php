<?php

namespace App\Modules\V1\HiringRequests\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RejectHiringOfferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'reason' => [
                'description' => 'Optional reason for rejecting the offer. It is shown in the hiring item details.',
                'example' => 'The offered terms do not match my expectations.',
            ],
        ];
    }
}
