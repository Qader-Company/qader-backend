<?php

namespace App\Modules\V1\TalentApplications\Application\Services;

use App\Modules\V1\Payments\Application\Services\PaidServiceAccessService;
use App\Modules\V1\Payments\Domain\ValueObjects\PaidServiceEnum;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Settings\PaidServicesSettings;

class TalentEvaluationAccessService
{
    public function __construct(
        private readonly PaidServiceAccessService $payments,
        private readonly PaidServicesSettings $settings,
    ) {}

    /** @return array{is_available: bool, is_locked: bool, can_view: bool, is_purchased: bool, payment_required: bool} */
    public function status(Talent $talent): array
    {
        $application = $this->evaluationApplication($talent);
        $hasReport = $application !== null;
        $paymentRequired = $hasReport && $this->service($application)?->paymentRequired($this->settings) === true;
        $purchased = $hasReport && $this->payments->talentHasEvaluation($talent->user_id, $application);
        $isLocked = $paymentRequired && ! $purchased;

        return [
            'is_available' => $hasReport,
            'is_locked' => $isLocked,
            'can_view' => $hasReport && ! $isLocked,
            'is_purchased' => $purchased,
            'payment_required' => $paymentRequired,
        ];
    }

    public function evaluationApplication(Talent $talent): ?TalentApplication
    {
        return TalentApplication::query()
            ->where('talent_id', $talent->id)
            ->quizCleared()
            ->whereIn('status', [TalentApplicationStatusEnum::ACCEPTED->value, TalentApplicationStatusEnum::REJECTED->value])
            ->where(function ($query): void {
                $query
                    ->whereHas('evaluation')
                    ->orWhereHas('interviews.evaluation');
            })
            ->latest('id')
            ->first();
    }

    public function hasReport(TalentApplication $application): bool
    {
        if (! in_array($application->status, [TalentApplicationStatusEnum::ACCEPTED, TalentApplicationStatusEnum::REJECTED], true)) {
            return false;
        }

        return ! $application->hasPendingQuiz() && (
            $application->evaluation()->exists()
            || $application->interviews()->whereHas('evaluation')->exists()
        );
    }

    public function service(TalentApplication $application): ?PaidServiceEnum
    {
        return $this->payments->evaluationService($application);
    }
}
