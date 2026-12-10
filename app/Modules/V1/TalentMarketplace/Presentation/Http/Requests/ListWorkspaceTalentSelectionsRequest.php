<?php

namespace App\Modules\V1\TalentMarketplace\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListWorkspaceTalentSelectionsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'display_currency_id' => ['nullable', 'integer', Rule::exists('currencies', 'id')->where('is_active', true)],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'display_currency_id' => [
                'description' => 'Optional active currency ID used only to display converted indicative salaries.',
                'example' => 2,
            ],
        ];
    }
}
