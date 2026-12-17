<?php

namespace App\Modules\V1\HiringRequests\Presentation\Http\Requests;

use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringContractTypeEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SendReplacementOfferRequest extends FormRequest
{
    public function rules(): array
    {
        $usePrevious = $this->boolean('use_previous_offer');

        return [
            'talent_id' => ['required', 'integer', 'exists:talents,id'],
            'use_previous_offer' => ['required', 'boolean'],
            'contract_type' => [Rule::requiredIf(! $usePrevious), 'nullable', Rule::enum(HiringContractTypeEnum::class)],
            'interview_required' => [Rule::requiredIf(! $usePrevious), 'nullable', 'boolean'],
            'salary_amount' => [Rule::requiredIf(! $usePrevious), 'nullable', 'numeric', 'gt:0', 'decimal:0,4'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'talent_id' => ['description' => 'Suggested replacement talent ID.', 'example' => 22],
            'use_previous_offer' => ['description' => 'Copy the rejected item offer and contract choices.', 'example' => false],
            'contract_type' => ['description' => 'Required when use_previous_offer is false.', 'example' => 'managed'],
            'interview_required' => ['description' => 'Required when use_previous_offer is false.', 'example' => true],
            'salary_amount' => ['description' => 'Required when use_previous_offer is false and must fit the replacement talent range.', 'example' => 6500],
        ];
    }
}
