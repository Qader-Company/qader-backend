<?php

namespace App\Modules\V1\TalentApplications\Presentation\Http\Requests;

use App\Modules\V1\TalentApplications\Domain\ValueObjects\InterviewModeEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReplaceTalentInterviewSlotsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'interviewer_admin_ids' => ['sometimes', 'array', 'min:1'],
            'interviewer_admin_ids.*' => ['required', 'integer', 'distinct', 'exists:admins,id'],
            'meeting_url' => ['nullable', 'url:http,https', 'max:2048'],
            'slots' => ['required', 'array', 'min:2', 'max:20'],
            'slots.*.mode' => ['required', Rule::enum(InterviewModeEnum::class)],
            'slots.*.start' => ['required', 'date', 'after:now', 'distinct'],
            'slots.*.location' => ['nullable', 'required_if:slots.*.mode,offline', 'string', 'max:500'],
            'slots.*.latitude' => ['nullable', 'required_with:slots.*.longitude', 'numeric', 'between:-90,90'],
            'slots.*.longitude' => ['nullable', 'required_with:slots.*.latitude', 'numeric', 'between:-180,180'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'interviewer_admin_ids' => [
                'description' => 'Optional replacement interviewer IDs. Omit this field to keep the current interviewers.',
                'example' => [2, 3],
            ],
        ];
    }
}
