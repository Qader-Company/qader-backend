<?php

namespace App\Modules\V1\HiringRequests\Application\Services;

use App\Modules\V1\AccessControl\Application\Services\WorkspaceAccessService;
use App\Modules\V1\AccessControl\Domain\ValueObjects\ClientPermissionEnum;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestEvent;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestItem;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestItemStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestStatusEnum;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

class HiredTalentService
{
    private const RELATIONS = [
        'talent.user',
        'talent.residenceCountry.translations',
        'talent.residenceCity.translations',
        'jobTitle',
        'latestOffer.currency.translations',
        'hiringRequest.workspace',
        'hiringRequest.completedEvent.actor',
    ];

    public function __construct(private readonly WorkspaceAccessService $access) {}

    public function paginate(User $user, Workspace $workspace, array $filters): LengthAwarePaginator
    {
        $this->access->authorize($user, $workspace, ClientPermissionEnum::HIRING_REQUESTS_VIEW->value);

        return $this->paginateQuery($workspace, $filters);
    }

    public function paginateForAdmin(int $clientId, int $workspaceId, array $filters): LengthAwarePaginator
    {
        return $this->paginateQuery($this->adminWorkspace($clientId, $workspaceId), $filters);
    }

    public function showForAdmin(int $clientId, int $workspaceId, int $itemId): HiringRequestItem
    {
        return $this->query($this->adminWorkspace($clientId, $workspaceId))->findOrFail($itemId);
    }

    private function paginateQuery(Workspace $workspace, array $filters): LengthAwarePaginator
    {

        $completedAt = HiringRequestEvent::query()
            ->select('created_at')
            ->whereColumn('hiring_request_id', 'hiring_request_items.hiring_request_id')
            ->where('action', 'completed')
            ->latest('created_at')
            ->limit(1);

        return $this->query($workspace)
            ->when($filters['search'] ?? null, function (Builder $query, string $search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(function (Builder $query) use ($like): void {
                    $query->whereHas('talent', fn (Builder $talent) => $talent
                        ->where('talent_code', 'like', $like)
                        ->orWhere('phone_number', 'like', $like)
                        ->orWhereHas('user', fn (Builder $user) => $user
                            ->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('email', 'like', $like)))
                        ->orWhereHas('jobTitle', fn (Builder $jobTitle) => $jobTitle->where('name', 'like', $like));
                });
            })
            ->when($filters['contract_type'] ?? null, fn (Builder $query, string $type) => $query->where('contract_type', $type))
            ->when($filters['contracted_from'] ?? null, fn (Builder $query, string $date) => $query->whereHas('hiringRequest.completedEvent', fn (Builder $event) => $event->whereDate('created_at', '>=', $date)))
            ->when($filters['contracted_to'] ?? null, fn (Builder $query, string $date) => $query->whereHas('hiringRequest.completedEvent', fn (Builder $event) => $event->whereDate('created_at', '<=', $date)))
            ->orderBy($completedAt, ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc')
            ->orderBy('hiring_request_items.id', ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc')
            ->paginate((int) ($filters['per_page'] ?? 15));
    }

    public function show(User $user, Workspace $workspace, int $itemId): HiringRequestItem
    {
        $this->access->authorize($user, $workspace, ClientPermissionEnum::HIRING_REQUESTS_VIEW->value);

        return $this->query($workspace)->findOrFail($itemId);
    }

    private function query(Workspace $workspace): Builder
    {
        return HiringRequestItem::query()
            ->where('status', HiringRequestItemStatusEnum::ACCEPTED->value)
            ->whereHas('hiringRequest', fn (Builder $request) => $request
                ->where('workspace_id', $workspace->id)
                ->where('status', HiringRequestStatusEnum::COMPLETED->value)
                ->whereHas('completedEvent'))
            ->with(self::RELATIONS);
    }

    private function adminWorkspace(int $clientId, int $workspaceId): Workspace
    {
        return Workspace::query()
            ->where('owner_client_id', $clientId)
            ->findOrFail($workspaceId);
    }
}
