<?php

namespace App\Modules\V1\TalentApplications\Presentation\Http\Requests;

use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringInterviewStatusEnum;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\InterviewStatusEnum;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\InterviewTypeEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListAdminInterviewsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'scope' => ['nullable', Rule::in(['all', 'my'])],
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'array'],
            'status.*' => [Rule::in(array_values(array_unique([
                ...array_column(InterviewStatusEnum::cases(), 'value'),
                ...array_column(HiringInterviewStatusEnum::cases(), 'value'),
            ])))],
            'type' => ['nullable', 'array'],
            'type.*' => [Rule::enum(InterviewTypeEnum::class)],
            'interview_type' => ['nullable', 'array'],
            'interview_type.*' => [Rule::enum(InterviewTypeEnum::class)],
            'interviewer_admin_id' => ['nullable', 'integer', 'exists:admins,id'],
            'scheduled_from' => ['nullable', 'date'],
            'scheduled_to' => ['nullable', 'date', 'after_or_equal:scheduled_from'],
            'sort' => ['nullable', Rule::in(['newest', 'oldest'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'scope' => ['description' => 'Use all or my.', 'example' => 'all'],
            'search' => ['description' => 'Search by talent, request, workspace, or job title.', 'example' => 'Backend Developer'],
            'status' => ['description' => 'Filter by application or hiring interview statuses.', 'example' => ['confirmed']],
            'interview_type' => ['description' => 'Filter application interviews by HR, technical, general, or final type.', 'example' => ['technical']],
            'type' => ['description' => 'Legacy alias of interview_type.', 'example' => ['technical']],
            'interviewer_admin_id' => ['description' => 'Filter by the responsible interviewer or hiring admin.', 'example' => 2],
            'scheduled_from' => ['description' => 'Scheduled date from.', 'example' => '2026-12-01'],
            'scheduled_to' => ['description' => 'Scheduled date to.', 'example' => '2026-12-31'],
            'sort' => ['description' => 'Sort by creation date.', 'example' => 'newest'],
            'per_page' => ['description' => 'Number of records per page.', 'example' => 20],
        ];
    }
}
