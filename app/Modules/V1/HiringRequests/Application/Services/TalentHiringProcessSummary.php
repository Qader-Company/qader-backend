<?php

namespace App\Modules\V1\HiringRequests\Application\Services;

use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestItem;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestItemStatusEnum;
use App\Modules\V1\Users\Domain\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class TalentHiringProcessSummary
{
    /** @return array{value: int, current_period_count: int, previous_period_count: int, trend_percentage: float|null, period: string} */
    public function forUser(User $user): array
    {
        $talentId = $user->talent?->id;
        if ($talentId === null) {
            throw new NotFoundHttpException(__('talents.profile.not_found'));
        }

        $active = HiringRequestItem::query()
            ->where('talent_id', $talentId)
            ->whereIn('status', [
                HiringRequestItemStatusEnum::OFFER->value,
                HiringRequestItemStatusEnum::INTERVIEW->value,
                HiringRequestItemStatusEnum::ACCEPTED->value,
                HiringRequestItemStatusEnum::ON_HOLD->value,
            ])
            ->whereHas('offers', fn (Builder $query) => $query->whereNotNull('sent_at'));

        $currentStart = now()->startOfMonth();
        $nextStart = $currentStart->copy()->addMonth();
        $previousStart = $currentStart->copy()->subMonth();
        $currentPeriodCount = (clone $active)
            ->where('created_at', '>=', $currentStart)
            ->where('created_at', '<', $nextStart)
            ->count();
        $previousPeriodCount = (clone $active)
            ->where('created_at', '>=', $previousStart)
            ->where('created_at', '<', $currentStart)
            ->count();

        return [
            'value' => (clone $active)->count(),
            'current_period_count' => $currentPeriodCount,
            'previous_period_count' => $previousPeriodCount,
            'trend_percentage' => $this->trend($currentPeriodCount, $previousPeriodCount),
            'period' => 'month',
        ];
    }

    private function trend(int $current, int $previous): ?float
    {
        if ($previous === 0) {
            return $current === 0 ? 0.0 : null;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }
}
