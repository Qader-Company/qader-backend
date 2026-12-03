<?php

namespace App\Modules\V1\HiringRequests\Presentation\Http\Requests;

use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringOfferSortEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringOfferStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestItemStatusEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListTalentHiringOffersRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'array'],
            'status.*' => [Rule::enum(HiringRequestItemStatusEnum::class)],
            'offer_status' => ['nullable', 'array'],
            'offer_status.*' => [Rule::enum(HiringOfferStatusEnum::class)],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'sort' => ['nullable', Rule::enum(HiringOfferSortEnum::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'search' => [
                'description' => 'Search by offer reference, job title, or company name.',
                'example' => 'Backend Developer',
            ],
            'status' => [
                'description' => 'Filter by one or more hiring item statuses.',
                'example' => [HiringRequestItemStatusEnum::OFFER->value],
            ],
            'offer_status' => [
                'description' => 'Filter by one or more latest offer statuses.',
                'example' => [HiringOfferStatusEnum::PENDING->value],
            ],
            'date_from' => [
                'description' => 'Include offers created on or after this date (YYYY-MM-DD). Omit both date filters for All Dates.',
                'example' => '2026-11-01',
            ],
            'date_to' => [
                'description' => 'Include offers created on or before this date (YYYY-MM-DD).',
                'example' => '2026-11-30',
            ],
            'sort' => [
                'description' => 'Sort offers by creation date. Supported values: newest, oldest.',
                'example' => HiringOfferSortEnum::NEWEST->value,
            ],
            'per_page' => [
                'description' => 'Number of offers per page.',
                'example' => 15,
            ],
        ];
    }
}
