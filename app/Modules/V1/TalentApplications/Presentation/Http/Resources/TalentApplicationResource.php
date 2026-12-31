<?php

namespace App\Modules\V1\TalentApplications\Presentation\Http\Resources;

use App\Modules\V1\TalentApplications\Domain\ValueObjects\InterviewStatusEnum;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationScreenStateEnum;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\TalentApplications\Presentation\Support\TalentApplicationScreenMessage;
use App\Support\ApiMetadata\EnumLabel;
use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TalentApplicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $quizPending = $this->resource->hasPendingQuiz();
        $status = $quizPending
            ? TalentApplicationStatusEnum::UNDER_REVIEW->value
            : ($this->status instanceof BackedEnum ? $this->status->value : $this->status);
        $isBlacklisted = ! $quizPending && $this->blacklistEntry !== null && $this->blacklistEntry->removed_at === null;
        $screenState = $quizPending ? TalentApplicationScreenStateEnum::QUIZ_REQUIRED : $this->screenState();

        return [
            'id' => $this->id,
            'interview_required' => $this->interview_required,
            'quiz_required' => $this->quiz_required,
            'status' => $status,
            'status_label' => EnumLabel::for($status, 'application_statuses'),
            'application_status' => $status,
            'effective_status' => $isBlacklisted ? 'blacklisted' : $status,
            'screen_state' => $screenState->value,
            'status_message' => TalentApplicationScreenMessage::for($screenState),
            'submitted_at' => $this->submitted_at,
            'review_decided_at' => $quizPending ? null : $this->review_decided_at,
            'rejected_stage' => $status === TalentApplicationStatusEnum::REJECTED->value
                && $this->relationLoaded('interviews')
                    ? ($this->interviews->isEmpty() ? 'before_interview' : 'after_interview')
                    : null,
            'reapply_at' => $quizPending ? null : $this->reapply_at,
            'can_reapply' => $status === TalentApplicationStatusEnum::REJECTED->value
                && ! $isBlacklisted
                && $this->reapply_at?->isPast() === true,
            'is_blacklisted' => $isBlacklisted,
            'profile_completion_at_submission' => $this->profile_completion_at_submission,
            'snapshot_version' => $this->snapshot_version,
            'snapshot_captured_at' => $this->snapshot_captured_at,
            'submitted_cv' => $this->when(
                $this->getFirstMedia('submitted_cv') !== null,
                fn () => [
                    'id' => $this->getFirstMedia('submitted_cv')->id,
                    'file_name' => $this->getFirstMedia('submitted_cv')->file_name,
                    'download_url' => route('talent.profile.media.download', [
                        'media' => $this->getFirstMedia('submitted_cv')->id,
                    ]),
                ],
            ),
            'interview' => $this->whenLoaded(
                'interview',
                fn () => ! $quizPending && $this->interview ? new TalentInterviewResource($this->interview) : null,
            ),
            'current_interview' => $this->whenLoaded(
                'interview',
                fn () => ! $quizPending && $this->interview ? new TalentInterviewResource($this->interview) : null,
            ),
            'interview_history' => $this->whenLoaded(
                'interviews',
                fn () => $quizPending ? [] : TalentInterviewResource::collection($this->interviews),
            ),
        ];
    }

    private function screenState(): TalentApplicationScreenStateEnum
    {
        if ($this->blacklistEntry !== null && $this->blacklistEntry->removed_at === null) {
            return TalentApplicationScreenStateEnum::BLACKLISTED;
        }

        return match ($this->status) {
            TalentApplicationStatusEnum::SUBMITTED,
            TalentApplicationStatusEnum::UNDER_REVIEW => TalentApplicationScreenStateEnum::UNDER_REVIEW,
            TalentApplicationStatusEnum::REJECTED => TalentApplicationScreenStateEnum::REJECTED,
            TalentApplicationStatusEnum::ACCEPTED => TalentApplicationScreenStateEnum::ACCEPTED,
            TalentApplicationStatusEnum::INTERVIEW_REQUIRED,
            TalentApplicationStatusEnum::SCHEDULED => match ($this->interview?->status) {
                // Every offered slot passed unchosen: the talent waits for new times instead of an empty picker.
                InterviewStatusEnum::AWAITING_SLOT_SELECTION => $this->interview->hasOnlyExpiredSlots()
                    ? TalentApplicationScreenStateEnum::AWAITING_NEW_INTERVIEW_SLOTS
                    : TalentApplicationScreenStateEnum::INTERVIEW_SLOT_REQUIRED,
                InterviewStatusEnum::AWAITING_NEW_SLOTS => TalentApplicationScreenStateEnum::AWAITING_NEW_INTERVIEW_SLOTS,
                InterviewStatusEnum::CONFIRMED => TalentApplicationScreenStateEnum::INTERVIEW_CONFIRMED,
                InterviewStatusEnum::IN_PROGRESS => TalentApplicationScreenStateEnum::INTERVIEW_IN_PROGRESS,
                InterviewStatusEnum::COMPLETED => TalentApplicationScreenStateEnum::INTERVIEW_COMPLETED,
                InterviewStatusEnum::CANCELLED => TalentApplicationScreenStateEnum::INTERVIEW_CANCELLED,
                default => TalentApplicationScreenStateEnum::INTERVIEW_SLOT_REQUIRED,
            },
        };
    }
}
