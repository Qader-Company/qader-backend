<?php

namespace App\Modules\V1\TalentApplications\Presentation\Http\Resources;

use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Support\ApiMetadata\EnumLabel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminTalentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $activeBlacklist = $this->blacklistEntry?->removed_at === null ? $this->blacklistEntry : null;
        $applicationStatus = $this->status instanceof TalentApplicationStatusEnum
            ? $this->status->value
            : (string) $this->status;

        return [
            'id' => $this->talent_id,
            'application_id' => $this->id,
            'application_status' => $applicationStatus,
            'application_status_label' => EnumLabel::for($applicationStatus, 'application_statuses'),
            'effective_status' => $activeBlacklist ? 'blacklisted' : $applicationStatus,
            'talent' => [
                'talent_code' => $this->talent?->talent_code,
                'full_name' => trim(($this->talent?->user?->first_name ?? '').' '.($this->talent?->user?->last_name ?? '')),
                'email' => $this->talent?->user?->email,
                'phone_country_code' => $this->talent?->phone_country_code,
                'phone_number' => $this->talent?->phone_number,
                'professional_field_id' => $this->talent?->professional_field_id,
                'job_title_id' => $this->talent?->job_title_id,
                'job_title' => $this->talent?->jobTitle === null ? null : [
                    'id' => $this->talent->jobTitle->id,
                    'name' => $this->talent->jobTitle->name,
                ],
                'seniority_level' => $this->talent?->seniority_level?->value,
                'years_of_experience' => $this->talent?->years_of_experience,
                'is_profile_active' => (bool) $this->talent?->is_profile_active,
                'expected_salary' => [
                    'minimum' => $this->talent?->expected_salary_min,
                    'maximum' => $this->talent?->expected_salary_max,
                    'currency' => $this->talent?->expectedCurrency === null ? null : [
                        'id' => $this->talent->expectedCurrency->id,
                        'code' => $this->talent->expectedCurrency->code,
                        'symbol' => $this->talent->expectedCurrency->symbol,
                        'name' => $this->talent->expectedCurrency->name,
                    ],
                ],
            ],
            'submitted_at' => $this->submitted_at,
            'reviewer' => $this->assignedAdmin === null
                ? null
                : new AdminSummaryResource($this->assignedAdmin),
            'decision' => [
                'decided_at' => $this->review_decided_at,
                'decided_by' => $this->reviewDecidedBy === null
                    ? null
                    : new AdminSummaryResource($this->reviewDecidedBy),
                'reapply_at' => $this->reapply_at,
                'rejection_stage' => $applicationStatus !== 'rejected'
                    ? null
                    : ($this->interviews->isEmpty() ? 'before_interview' : 'after_interview'),
            ],
            'blacklist' => $activeBlacklist === null ? null : [
                'reason' => $activeBlacklist->blacklist_reason,
                'blocked_at' => $activeBlacklist->blocked_at,
                'blocked_by_admin_id' => $activeBlacklist->blocked_by_admin_id,
            ],
            'available_actions' => $this->available_actions ?? [],
        ];
    }
}
