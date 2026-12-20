<?php

namespace App\Modules\V1\HiringRequests\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class NegotiateHiringOfferSalaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'salary_amount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'salary_amount' => [
                'description' => 'Revised monthly salary. All other terms are copied from the latest offer and cannot be negotiated here.',
                'example' => 27000,
            ],
        ];
    }
}
