<?php

namespace App\Modules\V1\HiringRequests\Presentation\Http\Requests;

use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListClientHiringRequestsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(HiringRequestStatusEnum::class)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'search' => ['description' => 'Search by hiring request reference or an item job title.', 'example' => 'Backend Developer'],
            'status' => ['description' => 'Filter by hiring request status.', 'example' => 'active'],
            'date_from' => ['description' => 'Include requests created on or after this date.', 'example' => '2026-12-01'],
            'date_to' => ['description' => 'Include requests created on or before this date.', 'example' => '2026-12-31'],
            'per_page' => ['description' => 'Items per page from 1 to 100.', 'example' => 15],
        ];
    }
}
