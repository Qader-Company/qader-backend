<?php

namespace App\Modules\V1\TalentApplications\Presentation\Http\Resources;

use App\Support\ApiMetadata\EnumLabel;
use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminTalentApplicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $cv = $this->getFirstMedia('submitted_cv');

        return [
            'id' => $this->id,
            'interview_required' => $this->interview_required,
            'quiz_required' => $this->quiz_required,
            'status' => $this->status instanceof BackedEnum ? $this->status->value : $this->status,
            'status_label' => EnumLabel::for($this->status, 'application_statuses'),
            'submitted_at' => $this->submitted_at,
            'profile_completion_at_submission' => $this->profile_completion_at_submission,
            'snapshot_version' => $this->snapshot_version,
            'snapshot_captured_at' => $this->snapshot_captured_at,
            'submission_snapshot' => $this->submission_snapshot,
            'submitted_cv' => $cv === null ? null : [
                'id' => $cv->id,
                'file_name' => $cv->file_name,
                'download_url' => route('admin.talent-applications.cv.download', ['application' => $this->id]),
            ],
            'reviewer' => $this->assignedAdmin === null
                ? null
                : new AdminSummaryResource($this->assignedAdmin),
            'evaluation' => $this->evaluation === null
                ? null
                : new TalentEvaluationResource($this->evaluation),
            'interview' => $this->interview === null
                ? null
                : new InterviewResource($this->interview),
            'rejection' => $this->statusValue() !== 'rejected' ? null : [
                'decided_at' => $this->review_decided_at,
                'reapply_at' => $this->reapply_at,
                'stage' => $this->relationLoaded('interviews')
                    ? ($this->interviews->isEmpty() ? 'before_interview' : 'after_interview')
                    : null,
                'blacklisted' => $this->blacklistEntry !== null && $this->blacklistEntry->removed_at === null,
                'blacklist_reason' => $this->blacklistEntry?->removed_at === null
                    ? $this->blacklistEntry?->blacklist_reason
                    : null,
            ],
            'available_actions' => $this->available_actions ?? [],
        ];
    }

    private function statusValue(): string
    {
        return $this->status instanceof BackedEnum ? $this->status->value : $this->status;
    }
}
