<?php

namespace App\Modules\V1\TalentMarketplace\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DisplayMarketplaceCurrencyRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'display_currency_id' => [
                'nullable',
                'integer',
                Rule::exists('currencies', 'id')->where('is_active', true),
            ],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'display_currency_id' => [
                'description' => 'Active currency used only to convert salaries for display. Defaults to USD.',
                'example' => 1,
            ],
        ];
    }
}
