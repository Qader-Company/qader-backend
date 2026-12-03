<?php

namespace App\Modules\V1\HiringRequests\Presentation\Http\Requests;

use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringContractTypeEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListHiredTalentsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'contract_type' => ['nullable', Rule::enum(HiringContractTypeEnum::class)],
            'contracted_from' => ['nullable', 'date_format:Y-m-d'],
            'contracted_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:contracted_from'],
            'sort' => ['nullable', Rule::in(['newest', 'oldest'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'search' => ['description' => 'Search by talent name, code, email, phone, or job title.', 'example' => 'Backend Developer'],
            'contract_type' => ['description' => 'Filter by contract type.', 'example' => 'managed'],
            'contracted_from' => ['description' => 'Completion date from (YYYY-MM-DD).', 'example' => '2026-11-01'],
            'contracted_to' => ['description' => 'Completion date to (YYYY-MM-DD).', 'example' => '2026-11-30'],
            'sort' => ['description' => 'Sort by hiring request completion date.', 'example' => 'newest'],
            'per_page' => ['description' => 'Number of records per page.', 'example' => 15],
        ];
    }
}
