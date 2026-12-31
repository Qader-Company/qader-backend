<?php

namespace App\Modules\V1\HiringRequests\Application\Services;

use App\Modules\V1\Admins\Domain\Models\Admin;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestItem;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringDecisionEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestItemStatusEnum;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class HiringDecisionWorkflow
{
    private const RELATIONS = [
        'hiringRequest.workspace.media', 'hiringRequest.workspace.industries.translations',
        'hiringRequest.workspace.city.translations', 'hiringRequest.workspace.country.translations',
        'talent.user', 'talent.jobTitle', 'talent.expectedCurrency.translations', 'jobTitle',
        'latestOffer.currency.translations', 'latestOffer.sentByAdmin.user',
        'offers.currency.translations', 'offers.sentByAdmin.user', 'interview',
    ];

    public function __construct(private readonly HiringEventRecorder $events) {}

    public function submitAsClient(User $user, Workspace $workspace, int $itemId, HiringDecisionEnum $decision, ?string $reason): HiringRequestItem
    {
        return $this->submit($user, $itemId, 'client', $decision, $reason, false,
            fn (Builder $query) => $query->whereHas('hiringRequest', fn (Builder $request) => $request->where('workspace_id', $workspace->id)));
    }

    public function submitAsTalent(User $user, int $itemId, HiringDecisionEnum $decision, ?string $reason): HiringRequestItem
    {
        $talentId = $user->talent()->value('id');

        return $this->submit($user, $itemId, 'talent', $decision, $reason, false,
            fn (Builder $query) => $query->where('talent_id', $talentId));
    }

    public function submitOnBehalf(User $user, Admin $admin, int $itemId, string $party, HiringDecisionEnum $decision, ?string $reason): HiringRequestItem
    {
        return $this->submit($user, $itemId, $party, $decision, $reason, true,
            fn (Builder $query) => $query->whereHas('hiringRequest', fn (Builder $request) => $request->where('assigned_admin_id', $admin->id)));
    }

    public function withdrawOnBehalf(User $user, Admin $admin, int $itemId, string $party): HiringRequestItem
    {
        return $this->withdraw($user, $itemId, $party,
            fn (Builder $query) => $query->whereHas('hiringRequest', fn (Builder $request) => $request->where('assigned_admin_id', $admin->id)));
    }

    private function submit(User $actor, int $itemId, string $party, HiringDecisionEnum $decision, ?string $reason, bool $adminOverride, callable $scope): HiringRequestItem
    {
        return DB::transaction(function () use ($actor, $itemId, $party, $decision, $reason, $adminOverride, $scope): HiringRequestItem {
            $query = HiringRequestItem::query();
            $scope($query);
            $item = $query->lockForUpdate()->findOrFail($itemId);
            $decisionField = $party.'_decision';
            if ($item->status !== HiringRequestItemStatusEnum::INTERVIEW || $item->decision_due_at === null || $item->{$decisionField} !== null) {
                throw new ConflictHttpException(__('hiring.decision_not_allowed'));
            }
            if (! $adminOverride && $party === 'talent' && now()->gt($item->decision_due_at)) {
                throw new ConflictHttpException(__('hiring.decision_deadline_expired'));
            }
            $item->update([
                $decisionField => $decision,
                $party.'_decision_reason' => $reason,
                $party.'_decided_at' => now(),
            ]);
            $item->refresh();
            $item->update(['status' => $this->statusFromDecisions($item)]);
            $this->events->record($item, $actor, $adminOverride ? 'decision_recorded_on_behalf' : 'decision_recorded', [
                'party' => $party, 'decision' => $decision->value, 'reason' => $reason,
            ]);

            return $item->refresh()->load(self::RELATIONS);
        });
    }

    private function withdraw(User $actor, int $itemId, string $party, callable $scope): HiringRequestItem
    {
        return DB::transaction(function () use ($actor, $itemId, $party, $scope): HiringRequestItem {
            $query = HiringRequestItem::query();
            $scope($query);
            $item = $query->lockForUpdate()->findOrFail($itemId);
            $decisionField = $party.'_decision';
            if (! in_array($item->status, [HiringRequestItemStatusEnum::INTERVIEW, HiringRequestItemStatusEnum::REJECTED, HiringRequestItemStatusEnum::ACCEPTED], true)
                || $item->{$decisionField} === null) {
                throw new ConflictHttpException(__('hiring.decision_withdrawal_not_allowed'));
            }
            $previous = $item->{$decisionField};
            $item->update([
                $decisionField => null,
                $party.'_decision_reason' => null,
                $party.'_decided_at' => null,
            ]);
            $item->refresh();
            $item->update(['status' => $this->statusFromDecisions($item)]);
            $this->events->record($item, $actor, 'decision_withdrawn', [
                'party' => $party, 'previous_decision' => $previous->value,
            ]);

            return $item->refresh()->load(self::RELATIONS);
        });
    }

    private function statusFromDecisions(HiringRequestItem $item): HiringRequestItemStatusEnum
    {
        if ($item->client_decision === HiringDecisionEnum::REJECT || $item->talent_decision === HiringDecisionEnum::REJECT) {
            return HiringRequestItemStatusEnum::REJECTED;
        }

        if ($item->client_decision === HiringDecisionEnum::PROCEED && $item->talent_decision === HiringDecisionEnum::PROCEED) {
            return HiringRequestItemStatusEnum::ACCEPTED;
        }

        return HiringRequestItemStatusEnum::INTERVIEW;
    }
}
