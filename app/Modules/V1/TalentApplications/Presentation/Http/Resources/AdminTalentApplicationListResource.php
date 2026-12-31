<?php

namespace App\Modules\V1\TalentApplications\Presentation\Http\Resources;

use App\Support\ApiMetadata\EnumLabel;
use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminTalentApplicationListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $snapshot = $this->submission_snapshot ?? [];
        $user = $snapshot['user'] ?? [];
        $skillsAndExperiences = data_get($snapshot, 'sections.skills-and-experiences', []);
        $workPreferences = data_get($snapshot, 'sections.work-preferences', []);

        return [
            'id' => $this->id,
            'interview_required' => $this->interview_required,
            'quiz_required' => $this->quiz_required,
            'status' => $this->status instanceof BackedEnum ? $this->status->value : $this->status,
            'status_label' => EnumLabel::for($this->status, 'application_statuses'),
            'submitted_at' => $this->submitted_at,
            'talent' => [
                'id' => $this->talent_id,
                'full_name' => trim(($user['first_name'] ?? '').' '.($user['last_name'] ?? '')),
                'email' => $user['email'] ?? null,
                'professional_field_id' => $snapshot['professional_field_id'] ?? null,
                'job_title' => $skillsAndExperiences['job_title'] ?? null,
                'years_of_experience' => $skillsAndExperiences['years_of_experience'] ?? null,
                'expected_salary' => [
                    'minimum' => $workPreferences['expected_salary_min'] ?? null,
                    'maximum' => $workPreferences['expected_salary_max'] ?? null,
                    'currency' => $workPreferences['expected_currency'] ?? null,
                ],
            ],
            'reviewer' => $this->assignedAdmin === null
                ? null
                : new AdminSummaryResource($this->assignedAdmin),
            'review_decided_at' => $this->review_decided_at,
        ];
    }
}
