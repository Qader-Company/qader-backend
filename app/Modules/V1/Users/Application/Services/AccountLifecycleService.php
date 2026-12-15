<?php

namespace App\Modules\V1\Users\Application\Services;

use App\Modules\V1\Authentication\Domain\Services\OtpService;
use App\Modules\V1\Authentication\Domain\ValueObjects\OtpPurposeEnum;
use App\Modules\V1\Clients\Domain\Models\Client;
use App\Modules\V1\HiringRequests\Domain\Models\HiringOffer;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringOfferStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestStatusEnum;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Trash\Application\Services\TrashService;
use App\Modules\V1\Trash\Domain\Models\TrashEvent;
use App\Modules\V1\Users\Domain\Exceptions\AccountPendingDeletionException;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use App\Modules\V1\Workspaces\Domain\Models\WorkspaceMember;
use App\Settings\TrashSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AccountLifecycleService
{
    public function __construct(
        private readonly TrashSettings $settings,
        private readonly TrashService $trash,
        private readonly OtpService $otp,
    ) {}

    /** @return array{can_delete: bool, retention_days: int, blockers: array<int, string>} */
    public function eligibility(User $user): array
    {
        $profile = $this->activeProfile($user);
        $blockers = $this->blockers($user->type, $profile);

        return [
            'can_delete' => $blockers === [],
            'retention_days' => $this->retentionDays(),
            'blockers' => $blockers,
        ];
    }

    /** @return array{deleted_at: string, restore_until: string, retention_days: int} */
    public function delete(User $user): array
    {
        return DB::transaction(function () use ($user): array {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $profile = $this->activeProfile($lockedUser, true);
            $blockers = $this->blockers($lockedUser->type, $profile);

            if ($blockers !== []) {
                throw new ConflictHttpException($blockers[0]);
            }

            $profile->delete();
            $event = TrashEvent::query()
                ->where('resource_type', $profile->trashResourceType())
                ->where('resource_id', $profile->getKey())
                ->where('action', 'deleted')
                ->latest('id')
                ->first();
            $event?->forceFill([
                'metadata' => array_merge($event->metadata ?? [], ['self_deleted' => true]),
            ])->save();
            $lockedUser->forceFill(['is_active' => false])->save();
            $lockedUser->tokens()->delete();
            $lockedUser->userDevices()->delete();
            $profile->refresh();

            return [
                'deleted_at' => $profile->deleted_at->toIso8601String(),
                'restore_until' => $profile->deleted_at->copy()->addDays($this->retentionDays())->toIso8601String(),
                'retention_days' => $this->retentionDays(),
            ];
        });
    }

    public function sendRestorationOtp(string $email, PortalTypeEnum $portal): void
    {
        $user = $this->restorableUser($email, $portal);

        if ($user === null) {
            return;
        }

        $this->otp->generateAndSend(
            $user->email,
            OtpPurposeEnum::ACCOUNT_RESTORATION,
            $portal,
            trim($user->first_name.' '.$user->last_name),
        );
    }

    public function restore(string $email, string $otp, PortalTypeEnum $portal): User
    {
        $user = $this->restorableUser($email, $portal);
        $valid = $user !== null && $this->otp->validate(
            $email,
            $otp,
            OtpPurposeEnum::ACCOUNT_RESTORATION,
            $portal,
        );

        if (! $valid || $user === null) {
            throw ValidationException::withMessages([
                'otp' => [__('auth.invalid_or_expired_restoration_code')],
            ]);
        }

        return DB::transaction(function () use ($user, $portal): User {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $profile = $this->deletedProfile($lockedUser, $portal, true);
            $this->ensureRestorable($profile);
            $this->trash->restore($portal === PortalTypeEnum::TALENT ? 'talents' : 'clients', (int) $profile->getKey());

            return $lockedUser->refresh();
        });
    }

    public function assertNotPendingDeletion(User $user): void
    {
        $profile = $this->deletedProfile($user, $user->type);

        if ($profile === null || $profile->removed_from_trash_at !== null) {
            return;
        }

        $this->ensureRestorable($profile);

        throw new AccountPendingDeletionException(
            $profile->deleted_at->copy()->addDays($this->retentionDays())->toIso8601String(),
        );
    }

    /** @return array<int, string> */
    private function blockers(PortalTypeEnum $portal, Model $profile): array
    {
        if ($portal === PortalTypeEnum::TALENT) {
            $count = HiringOffer::query()
                ->where('status', HiringOfferStatusEnum::ACCEPTED->value)
                ->whereHas('item', fn ($query) => $query
                    ->where('talent_id', $profile->getKey())
                    ->whereHas('hiringRequest', fn ($request) => $request
                        ->where('status', HiringRequestStatusEnum::COMPLETED->value)))
                ->count();

            return $count > 0
                ? [__('auth.account_deletion_blocked_by_completed_hiring')]
                : [];
        }

        $ownedCount = Workspace::withTrashed()
            ->where('owner_client_id', $profile->getKey())
            ->whereNull('removed_from_trash_at')
            ->count();
        $membershipCount = WorkspaceMember::withTrashed()
            ->where('client_id', $profile->getKey())
            ->whereNull('workspace_members.removed_from_trash_at')
            ->whereExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('workspaces')
                ->whereColumn('workspaces.id', 'workspace_members.workspace_id')
                ->whereNull('workspaces.removed_from_trash_at'))
            ->count();

        $blockers = [];
        if ($ownedCount > 0) {
            $blockers[] = __('auth.account_deletion_blocked_by_owned_workspaces');
        }
        if ($membershipCount > 0) {
            $blockers[] = __('auth.account_deletion_blocked_by_memberships');
        }

        return $blockers;
    }

    private function activeProfile(User $user, bool $lock = false): Model
    {
        $query = $user->type === PortalTypeEnum::TALENT
            ? Talent::query()
            : Client::query();
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->where('user_id', $user->getKey())->firstOrFail();
    }

    private function deletedProfile(User $user, PortalTypeEnum $portal, bool $lock = false): Talent|Client|null
    {
        $query = $portal === PortalTypeEnum::TALENT
            ? Talent::withTrashed()
            : Client::withTrashed();
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->where('user_id', $user->getKey())->whereNotNull('deleted_at')->first();
    }

    private function restorableUser(string $email, PortalTypeEnum $portal): ?User
    {
        $user = User::query()
            ->where('email', strtolower($email))
            ->where('type', $portal->value)
            ->first();
        if ($user === null) {
            return null;
        }

        $profile = $this->deletedProfile($user, $portal);
        if ($profile === null || $profile->removed_from_trash_at !== null || $profile->deleted_at->copy()->addDays($this->retentionDays())->isPast()) {
            return null;
        }

        return $user;
    }

    private function ensureRestorable(Talent|Client|null $profile): void
    {
        if (
            $profile === null
            || $profile->removed_from_trash_at !== null
            || $profile->deleted_at->copy()->addDays($this->retentionDays())->isPast()
        ) {
            throw new ConflictHttpException(__('auth.account_restoration_period_expired'));
        }
    }

    private function retentionDays(): int
    {
        return max(1, $this->settings->retention_days);
    }
}
