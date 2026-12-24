<?php

namespace App\Modules\V1\TalentApplications\Application\Services;

use App\Modules\V1\AccessControl\Domain\ValueObjects\AdminPermissionEnum;
use App\Modules\V1\Admins\Domain\Models\Admin;
use App\Modules\V1\TalentApplications\Application\Contracts\InterviewCalendarGatewayInterface;
use App\Modules\V1\TalentApplications\Domain\Exceptions\InterviewScheduleConflictException;
use App\Modules\V1\TalentApplications\Domain\Models\Interview;
use App\Modules\V1\TalentApplications\Domain\Models\InterviewSlot;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplicationEvent;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplicationReviewerAssignment;
use App\Modules\V1\TalentApplications\Domain\Models\TalentBlacklistEntry;
use App\Modules\V1\TalentApplications\Domain\Models\TalentEvaluation;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\InterviewModeEnum;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\InterviewSlotStatusEnum;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\InterviewStatusEnum;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\ReapplyPolicyEnum;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\Users\Application\Services\UserAccessResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class TalentApplicationReviewWorkflow
{
    private const EVALUATION_FIELDS = [
        'technical_skills_rating',
        'communication_skills_rating',
        'problem_solving_rating',
        'soft_skills_rating',
        'recommended_salary_min',
        'recommended_salary_max',
        'currency_id',
        'hr_report',
        'technical_report',
        'psychology_report',
    ];

    public function __construct(
        private readonly InterviewStateSynchronizer $interviewSynchronizer,
        private readonly InterviewCalendarGatewayInterface $calendar,
    ) {}

    /** @param array<int, int> $applicationIds */
    public function assignReviewer(array $applicationIds, int $reviewerAdminId, Admin $actor): void
    {
        DB::transaction(function () use ($applicationIds, $reviewerAdminId, $actor): void {
            $reviewer = $this->lockAndValidateReviewer($reviewerAdminId);
            $ids = collect($applicationIds)->map(static fn ($id): int => (int) $id)->unique()->sort()->values();
            $applications = TalentApplication::query()
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($applications->count() !== $ids->count()) {
                throw ValidationException::withMessages([
                    'application_ids' => [__('talents.review.invalid_applications')],
                ]);
            }

            foreach ($applications as $application) {
                $this->ensureReviewIsOpen($application);
            }

            foreach ($applications as $application) {
                $this->assignLockedApplication($application, $reviewer, $actor);
            }
        });
    }

    public function startReview(int $applicationId, Admin $actor): TalentApplication
    {
        return DB::transaction(function () use ($applicationId, $actor): TalentApplication {
            $application = TalentApplication::query()->lockForUpdate()->findOrFail($applicationId);
            $this->ensureProfileIsActive($application);
            $this->ensureReviewIsOpen($application);

            if ($application->assigned_admin_id !== null && ! $this->isAssignedTo($application, $actor)) {
                throw new ConflictHttpException(__('talents.review.assigned_to_another_reviewer'));
            }

            if ($application->assigned_admin_id === null) {
                $this->assignLockedApplication($application, $actor, $actor);
                $application->refresh();
            }

            if ($this->status($application) === TalentApplicationStatusEnum::SUBMITTED) {
                $application->update(['status' => TalentApplicationStatusEnum::UNDER_REVIEW]);
                $this->recordEvent($application, $actor, 'review_started');
            }

            return $application->refresh();
        });
    }

    public function updateInterviewRequirement(int $applicationId, bool $required, Admin $actor): void
    {
        DB::transaction(function () use ($applicationId, $required, $actor): void {
            $application = TalentApplication::query()->lockForUpdate()->findOrFail($applicationId);
            $this->ensureCurrentReviewer($application, $actor);
            $this->ensureProfileIsActive($application);

            if ($this->status($application) !== TalentApplicationStatusEnum::UNDER_REVIEW || $application->interviews()->exists()) {
                throw new ConflictHttpException(__('talents.review.interview_requirement_not_editable'));
            }

            if ($application->interview_required === $required) {
                return;
            }

            $application->update(['interview_required' => $required]);
            $this->recordEvent($application, $actor, 'interview_requirement_updated', ['interview_required' => $required]);
        });
    }

    public function saveEvaluation(int $applicationId, array $data, Admin $actor): TalentEvaluation
    {
        return DB::transaction(function () use ($applicationId, $data, $actor): TalentEvaluation {
            $application = TalentApplication::query()->lockForUpdate()->findOrFail($applicationId);
            $this->ensureProfileIsActive($application);
            $this->ensureCurrentReviewer($application, $actor);

            if ($this->status($application) !== TalentApplicationStatusEnum::UNDER_REVIEW) {
                throw new ConflictHttpException(__('talents.review.evaluation_not_editable'));
            }

            return $this->persistEvaluation($application, $data, $actor);
        });
    }

    public function reject(int $applicationId, array $data, Admin $actor): TalentApplication
    {
        return DB::transaction(function () use ($applicationId, $data, $actor): TalentApplication {
            $application = TalentApplication::query()->lockForUpdate()->findOrFail($applicationId);
            if ($this->status($application) === TalentApplicationStatusEnum::UNDER_REVIEW) {
                $this->ensureDecisionAllowed($application, $actor);
            } else {
                $this->ensureInterviewDecisionAllowed($application, $actor);
            }
            $decidedAt = now();
            $policy = ReapplyPolicyEnum::from($data['reapply_policy']);
            $reapplyAt = $policy === ReapplyPolicyEnum::ALLOWED_AFTER_PERIOD
                ? $decidedAt->copy()->addMonthsNoOverflow((int) $data['reapply_after_months'])
                : null;

            $application->update([
                'status' => TalentApplicationStatusEnum::REJECTED,
                'review_decided_by_admin_id' => $actor->id,
                'review_decided_at' => $decidedAt,
                'reapply_at' => $reapplyAt,
            ]);

            if ($policy === ReapplyPolicyEnum::BLACKLISTED) {
                TalentBlacklistEntry::query()->create([
                    'talent_id' => $application->talent_id,
                    'application_id' => $application->id,
                    'blacklist_reason' => $data['blacklist_reason'],
                    'blocked_by_admin_id' => $actor->id,
                    'blocked_at' => $decidedAt,
                ]);
            }

            $this->recordEvent($application, $actor, 'application_rejected', [
                'reapply_policy' => $policy->value,
                'reapply_at' => $reapplyAt?->toISOString(),
                'after_interview' => $application->interviews()->exists(),
            ]);

            return $application->refresh();
        });
    }

    public function scheduleInterview(int $applicationId, array $data, Admin $actor): Interview
    {
        return DB::transaction(function () use ($applicationId, $data, $actor): Interview {
            $this->ensureMinimumSlots($data);
            $application = TalentApplication::query()->lockForUpdate()->findOrFail($applicationId);
            $this->ensureProfileIsActive($application);
            if (! $application->interview_required) {
                throw new ConflictHttpException(__('talents.review.interview_disabled'));
            }
            $status = $this->status($application);
            if ($status === TalentApplicationStatusEnum::UNDER_REVIEW) {
                $this->ensureCurrentReviewer($application, $actor);
                if (! $application->evaluation()->exists() || $this->containsEvaluationData($data)) {
                    $this->persistEvaluation($application, $data, $actor);
                }
                $this->ensureDecisionAllowed($application, $actor);
                $roundNumber = 1;
            } elseif ($status->isInterviewStage()) {
                $lastInterview = $this->ensureAnotherInterviewCanBeScheduled($application, $actor);
                $roundNumber = $lastInterview->round_number + 1;
            } else {
                throw new ConflictHttpException(__('talents.review.interview_schedule_not_allowed'));
            }
            $interviewerIds = collect($data['interviewer_admin_ids'])
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->sort()
                ->values();

            $interviewers = Admin::query()
                ->with('user')
                ->whereIn('id', $interviewerIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if (
                $interviewers->count() !== $interviewerIds->count()
                || $interviewers->contains(fn (Admin $admin): bool => ! (bool) $admin->user?->is_active)
            ) {
                throw ValidationException::withMessages([
                    'interviewer_admin_ids' => [__('talents.review.invalid_interviewers')],
                ]);
            }

            $slots = collect($data['slots'])->map(function (array $slot): array {
                $start = CarbonImmutable::parse($slot['start'])->utc();

                return [
                    'mode' => $slot['mode'],
                    'starts_at' => $start,
                    'ends_at' => $start->addMinutes(60),
                    'location' => $slot['mode'] === 'offline' ? ($slot['location'] ?? null) : null,
                    'latitude' => $slot['mode'] === 'offline' ? ($slot['latitude'] ?? null) : null,
                    'longitude' => $slot['mode'] === 'offline' ? ($slot['longitude'] ?? null) : null,
                    'status' => InterviewSlotStatusEnum::AVAILABLE->value,
                ];
            });

            if ($slots->pluck('starts_at')->map->getTimestamp()->duplicates()->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'slots' => [__('talents.review.duplicate_slots')],
                ]);
            }

            $conflicts = collect();
            foreach ($slots as $slot) {
                $matches = InterviewSlot::query()
                    ->whereIn('status', InterviewSlotStatusEnum::blockingValues())
                    ->whereHas('interview', fn ($query) => $query->whereNotIn('status', [
                        InterviewStatusEnum::COMPLETED->value,
                        InterviewStatusEnum::CANCELLED->value,
                    ]))
                    ->where('starts_at', '<', $slot['ends_at'])
                    ->where('ends_at', '>', $slot['starts_at'])
                    ->whereHas('interview.admins', fn ($query) => $query->whereIn('admins.id', $interviewerIds))
                    ->with('interview.admins:id')
                    ->get();

                foreach ($matches as $match) {
                    $conflictingAdminIds = $match->interview->admins
                        ->pluck('id')
                        ->intersect($interviewerIds)
                        ->values()
                        ->all();
                    $conflicts->push([
                        'slot_id' => $match->id,
                        'start' => $match->starts_at->toISOString(),
                        'end' => $match->ends_at->toISOString(),
                        'interviewer_admin_ids' => $conflictingAdminIds,
                    ]);
                }
            }

            if ($conflicts->isNotEmpty()) {
                throw new InterviewScheduleConflictException(
                    $conflicts->unique('slot_id')->values()->all(),
                    __('talents.review.interviewer_time_conflict'),
                );
            }

            $interview = Interview::query()->create([
                'application_id' => $application->id,
                'round_number' => $roundNumber,
                'type' => $data['type'],
                'status' => InterviewStatusEnum::AWAITING_SLOT_SELECTION,
                'created_by_admin_id' => $actor->id,
                'meeting_url' => $slots->contains(
                    fn (array $slot): bool => $slot['mode'] === InterviewModeEnum::ONLINE->value
                ) ? ($data['meeting_url'] ?? null) : null,
            ]);
            $interview->admins()->attach($interviewerIds);
            $interview->slots()->createMany($slots->all());

            $application->update([
                'status' => TalentApplicationStatusEnum::INTERVIEW_REQUIRED,
                'review_decided_by_admin_id' => $actor->id,
                'review_decided_at' => now(),
            ]);
            $this->recordEvent($application, $actor, 'interview_scheduled', [
                'interview_id' => $interview->id,
                'round_number' => $roundNumber,
            ]);

            return $interview->load(['admins.user', 'slots']);
        });
    }

    public function replaceInterviewSlots(int $applicationId, array $data, Admin $actor): Interview
    {
        return DB::transaction(function () use ($applicationId, $data, $actor): Interview {
            $this->ensureMinimumSlots($data);
            $application = TalentApplication::query()->lockForUpdate()->findOrFail($applicationId);
            $this->ensureCurrentReviewer($application, $actor);

            if (! $this->status($application)->isInterviewStage()) {
                throw new ConflictHttpException(__('talents.review.replacement_slots_not_allowed'));
            }

            $interview = Interview::query()
                ->where('application_id', $application->id)
                ->latest('round_number')
                ->lockForUpdate()
                ->firstOrFail();

            if (! $interview->canBeRescheduled()) {
                throw new ConflictHttpException(__('talents.review.replacement_slots_not_allowed'));
            }

            $previousInterviewerIds = $interview->admins()->pluck('admins.id')->sort()->values();
            $interviewerIds = collect($data['interviewer_admin_ids'] ?? $previousInterviewerIds->all())
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->sort()
                ->values();

            if ($interviewerIds->isEmpty()) {
                throw ValidationException::withMessages([
                    'interviewer_admin_ids' => [__('talents.review.invalid_interviewers')],
                ]);
            }

            $interviewers = Admin::query()
                ->with('user')
                ->whereIn('id', $interviewerIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            if (
                $interviewers->count() !== $interviewerIds->count()
                || $interviewers->contains(fn (Admin $admin): bool => ! (bool) $admin->user?->is_active)
            ) {
                throw ValidationException::withMessages([
                    'interviewer_admin_ids' => [__('talents.review.invalid_interviewers')],
                ]);
            }

            $slots = collect($data['slots'])->map(function (array $slot): array {
                $start = CarbonImmutable::parse($slot['start'])->utc();

                return [
                    'mode' => $slot['mode'],
                    'starts_at' => $start,
                    'ends_at' => $start->addMinutes(60),
                    'location' => $slot['mode'] === 'offline' ? ($slot['location'] ?? null) : null,
                    'latitude' => $slot['mode'] === 'offline' ? ($slot['latitude'] ?? null) : null,
                    'longitude' => $slot['mode'] === 'offline' ? ($slot['longitude'] ?? null) : null,
                    'status' => InterviewSlotStatusEnum::AVAILABLE->value,
                ];
            });

            if ($slots->pluck('starts_at')->map->getTimestamp()->duplicates()->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'slots' => [__('talents.review.duplicate_slots')],
                ]);
            }

            $previouslyOfferedStarts = $interview->slots()
                ->whereIn('starts_at', $slots->pluck('starts_at')->all())
                ->pluck('starts_at');

            if ($previouslyOfferedStarts->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'slots' => [__('talents.review.previously_offered_slots')],
                ]);
            }

            $conflicts = collect();
            foreach ($slots as $slot) {
                $matches = InterviewSlot::query()
                    ->whereIn('status', InterviewSlotStatusEnum::blockingValues())
                    ->where('interview_id', '!=', $interview->id)
                    ->whereHas('interview', fn ($query) => $query->whereNotIn('status', [
                        InterviewStatusEnum::COMPLETED->value,
                        InterviewStatusEnum::CANCELLED->value,
                    ]))
                    ->where('starts_at', '<', $slot['ends_at'])
                    ->where('ends_at', '>', $slot['starts_at'])
                    ->whereHas('interview.admins', fn ($query) => $query->whereIn('admins.id', $interviewerIds))
                    ->with('interview.admins:id')
                    ->get();

                foreach ($matches as $match) {
                    $conflicts->push([
                        'slot_id' => $match->id,
                        'start' => $match->starts_at->toISOString(),
                        'end' => $match->ends_at->toISOString(),
                        'interviewer_admin_ids' => $match->interview->admins
                            ->pluck('id')
                            ->intersect($interviewerIds)
                            ->values()
                            ->all(),
                    ]);
                }
            }

            if ($conflicts->isNotEmpty()) {
                throw new InterviewScheduleConflictException(
                    $conflicts->unique('slot_id')->values()->all(),
                    __('talents.review.interviewer_time_conflict'),
                );
            }

            if ($interview->google_calendar_event_id) {
                $this->calendar->deleteEvent($interview->google_calendar_event_id);
            }

            $interview->slots()
                ->whereIn('status', InterviewSlotStatusEnum::blockingValues())
                ->update(['status' => InterviewSlotStatusEnum::CANCELLED->value]);

            $interview->slots()->createMany($slots->all());
            $interview->admins()->sync($interviewerIds);
            $hasOnlineSlot = $slots->contains(
                fn (array $slot): bool => $slot['mode'] === InterviewModeEnum::ONLINE->value
            );
            $interview->update([
                'status' => InterviewStatusEnum::AWAITING_SLOT_SELECTION,
                'rejected_slots_reason' => null,
                'google_calendar_event_id' => null,
                'meeting_url' => $hasOnlineSlot
                    ? ($data['meeting_url'] ?? null)
                    : null,
            ]);
            $application->update(['status' => TalentApplicationStatusEnum::INTERVIEW_REQUIRED]);
            $this->recordEvent($application, $actor, 'replacement_interview_slots_offered', [
                'interview_id' => $interview->id,
                'slots_count' => $slots->count(),
                'previous_interviewer_admin_ids' => $previousInterviewerIds->all(),
                'interviewer_admin_ids' => $interviewerIds->all(),
            ]);

            return $interview->refresh()->load(['admins.user', 'slots']);
        });
    }

    private function lockAndValidateReviewer(int $reviewerAdminId): Admin
    {
        $reviewer = Admin::query()->with('user')->lockForUpdate()->find($reviewerAdminId);
        $valid = $reviewer !== null
            && (bool) $reviewer->user?->is_active
            && UserAccessResolver::hasAnyPermission(
                $reviewer->user,
                [AdminPermissionEnum::TALENT_APPLICATIONS_REVIEW->value],
            );

        if (! $valid) {
            throw ValidationException::withMessages([
                'reviewer_admin_id' => [__('talents.review.invalid_reviewer')],
            ]);
        }

        return $reviewer;
    }

    private function assignLockedApplication(TalentApplication $application, Admin $reviewer, Admin $actor): void
    {
        if ($this->isAssignedTo($application, $reviewer)) {
            return;
        }

        $wasAssigned = $application->assigned_admin_id !== null;
        $assignedAt = now();
        $application->reviewerAssignments()->whereNull('ended_at')->update(['ended_at' => $assignedAt]);
        TalentApplicationReviewerAssignment::query()->create([
            'application_id' => $application->id,
            'reviewer_admin_id' => $reviewer->id,
            'assigned_by_admin_id' => $actor->id,
            'assigned_at' => $assignedAt,
        ]);
        $application->update(['assigned_admin_id' => $reviewer->id]);
        $this->recordEvent(
            $application,
            $actor,
            $wasAssigned ? 'reviewer_reassigned' : 'reviewer_assigned',
            ['reviewer_admin_id' => $reviewer->id],
        );
    }

    private function ensureReviewIsOpen(TalentApplication $application): void
    {
        if (! in_array($this->status($application), [
            TalentApplicationStatusEnum::SUBMITTED,
            TalentApplicationStatusEnum::UNDER_REVIEW,
        ], true)) {
            throw new ConflictHttpException(__('talents.review.application_closed'));
        }
    }

    private function ensureCurrentReviewer(TalentApplication $application, Admin $actor): void
    {
        if (! $this->isAssignedTo($application, $actor)) {
            throw new ConflictHttpException(__('talents.review.current_reviewer_required'));
        }
    }

    private function ensureProfileIsActive(TalentApplication $application): void
    {
        if (! (bool) $application->talent()->value('is_profile_active')) {
            throw new ConflictHttpException(__('talents.profile.inactive_for_evaluation'));
        }
    }

    private function persistEvaluation(
        TalentApplication $application,
        array $data,
        Admin $actor,
    ): TalentEvaluation {
        $evaluation = TalentEvaluation::query()->updateOrCreate(
            ['application_id' => $application->id],
            [
                'evaluator_admin_id' => $actor->id,
                ...Arr::only($data, self::EVALUATION_FIELDS),
            ],
        );

        if (array_key_exists('tips', $data)) {
            $evaluation->tips()->delete();
            foreach ($data['tips'] ?? [] as $index => $tip) {
                $evaluation->tips()->create([
                    ...$tip,
                    'display_order' => $index,
                ]);
            }
        }

        $this->recordEvent($application, $actor, 'evaluation_saved');

        return $evaluation->load(['tips', 'currency.translations', 'evaluator.user']);
    }

    private function containsEvaluationData(array $data): bool
    {
        return Arr::hasAny($data, [...self::EVALUATION_FIELDS, 'tips']);
    }

    private function ensureMinimumSlots(array $data): void
    {
        if (count($data['slots'] ?? []) < 2) {
            throw ValidationException::withMessages([
                'slots' => [__('talents.review.minimum_interview_slots')],
            ]);
        }
    }

    private function isAssignedTo(TalentApplication $application, Admin $admin): bool
    {
        return $application->assigned_admin_id !== null
            && (string) $application->assigned_admin_id === (string) $admin->getKey();
    }

    private function ensureDecisionAllowed(TalentApplication $application, Admin $actor): void
    {
        if ($this->status($application) !== TalentApplicationStatusEnum::UNDER_REVIEW) {
            throw new ConflictHttpException(__('talents.review.decision_not_allowed'));
        }

        $this->ensureCurrentReviewer($application, $actor);

        if (! $application->evaluation()->exists()) {
            throw new ConflictHttpException(__('talents.review.evaluation_required'));
        }

        if ($application->interview()->exists()) {
            throw new ConflictHttpException(__('talents.review.decision_already_recorded'));
        }
    }

    private function ensureInterviewDecisionAllowed(TalentApplication $application, Admin $actor): Interview
    {
        if (! $this->status($application)->isInterviewStage()) {
            throw new ConflictHttpException(__('talents.review.decision_not_allowed'));
        }

        $this->ensureCurrentReviewer($application, $actor);

        $interview = $application->interviews()
            ->with('evaluation')
            ->latest('round_number')
            ->lockForUpdate()
            ->first();

        if (
            $interview === null
            || $interview->status !== InterviewStatusEnum::COMPLETED
            || $interview->evaluation === null
        ) {
            throw new ConflictHttpException(__('talents.review.interview_evaluation_required'));
        }

        return $interview;
    }

    private function ensureAnotherInterviewCanBeScheduled(
        TalentApplication $application,
        Admin $actor,
    ): Interview {
        $this->ensureCurrentReviewer($application, $actor);

        $interview = $application->interviews()
            ->with(['application', 'selectedSlot', 'evaluation'])
            ->latest('round_number')
            ->lockForUpdate()
            ->first();

        if ($interview === null) {
            throw new ConflictHttpException(__('talents.review.interview_schedule_not_allowed'));
        }

        $interview = $this->interviewSynchronizer->synchronizeLocked($interview);
        if ($interview->status === InterviewStatusEnum::CANCELLED) {
            return $interview;
        }

        if (
            $interview->status !== InterviewStatusEnum::COMPLETED
            || $interview->evaluation === null
        ) {
            throw new ConflictHttpException(__('talents.review.interview_evaluation_required'));
        }

        return $interview;
    }

    private function status(TalentApplication $application): TalentApplicationStatusEnum
    {
        return $application->status instanceof TalentApplicationStatusEnum
            ? $application->status
            : TalentApplicationStatusEnum::from($application->status);
    }

    private function recordEvent(
        TalentApplication $application,
        Admin $actor,
        string $action,
        ?array $data = null,
    ): void {
        TalentApplicationEvent::query()->create([
            'application_id' => $application->id,
            'admin_id' => $actor->id,
            'action' => $action,
            'data' => $data,
            'created_at' => now(),
        ]);
    }
}
