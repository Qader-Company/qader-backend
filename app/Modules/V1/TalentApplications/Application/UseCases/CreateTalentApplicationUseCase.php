<?php

namespace App\Modules\V1\TalentApplications\Application\UseCases;

use App\Modules\V1\Payments\Application\Services\PaidServiceAccessService;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\Repositories\TalentApplicationRepositoryInterface;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\Talents\Application\Services\TalentProfileProgressService;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Settings\PaidServicesSettings;

class CreateTalentApplicationUseCase
{
    public function __construct(
        private readonly TalentApplicationRepositoryInterface $applications,
        private readonly TalentProfileProgressService $progress,
        private readonly PaidServiceAccessService $paidServices,
        private readonly PaidServicesSettings $settings,
    ) {}

    public function execute(Talent $talent): TalentApplication
    {
        $latest = $this->applications->findByTalentId($talent->id);
        if ($latest !== null && ! $this->canCreateAnotherAttempt($talent, $latest)) {
            return $latest;
        }

        $state = $this->progress->calculate($talent);
        $application = $this->applications->create(
            $talent->id,
            [
                'status' => 'submitted',
                'submitted_at' => now(),
                'submission_snapshot' => [
                    'talent_id' => $talent->id,
                    'user' => [
                        'first_name' => $talent->user->first_name,
                        'last_name' => $talent->user->last_name,
                        'email' => $talent->user->email,
                    ],
                    'professional_field_id' => $talent->professional_field_id,
                    'sections' => collect($state['steps'])
                        ->mapWithKeys(fn (array $step): array => [$step['key'] => $step['data']])
                        ->all(),
                ],
                'profile_completion_at_submission' => $state['completion_percentage'],
                'snapshot_version' => 1,
                'snapshot_captured_at' => now(),
            ],
        );

        if ($application->wasRecentlyCreated && ($cv = $talent->getFirstMedia('cv'))) {
            $cv->copy($application, 'submitted_cv', 'local');
        }

        return $application;
    }

    private function canCreateAnotherAttempt(Talent $talent, TalentApplication $application): bool
    {
        if ($application->status !== TalentApplicationStatusEnum::REJECTED || $application->hasPendingQuiz()) {
            return false;
        }

        if ($application->blacklistEntry()->whereNull('removed_at')->exists()) {
            return false;
        }

        if ($application->reapply_at?->isPast() === true) {
            return true;
        }

        return $this->settings->detailed_rejection_feedback_skips_reapply_waiting_period
            && $this->paidServices->talentHasEvaluation($talent->user_id, $application);
    }
}
