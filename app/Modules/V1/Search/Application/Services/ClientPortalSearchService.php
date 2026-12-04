<?php

namespace App\Modules\V1\Search\Application\Services;

use App\Modules\V1\AccessControl\Application\Services\WorkspaceAccessService;
use App\Modules\V1\AccessControl\Domain\ValueObjects\ClientPermissionEnum;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequest;
use App\Modules\V1\TalentMarketplace\Application\Services\TalentMarketplaceService;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ClientPortalSearchService
{
    public function __construct(
        private readonly WorkspaceAccessService $access,
        private readonly TalentMarketplaceService $marketplace,
    ) {}

    /** @return array{query: string, requests: Collection, talents: Collection, companies: Collection} */
    public function search(User $user, Workspace $workspace, string $term, int $limit): array
    {
        $member = $this->access->member($user, $workspace);
        $this->access->ensureActive($workspace);
        $term = trim($term);
        $like = '%'.addcslashes($term, '%_\\').'%';

        $requests = collect();
        if ($this->access->allows($member, ClientPermissionEnum::HIRING_REQUESTS_VIEW->value)) {
            $requests = HiringRequest::query()
                ->where('workspace_id', $workspace->id)
                ->where(function (Builder $query) use ($like): void {
                    $query->where('reference', 'like', $like)
                        ->orWhereHas('items', fn (Builder $items) => $items
                            ->where('reference', 'like', $like)
                            ->orWhereHas('jobTitle', fn (Builder $jobTitle) => $jobTitle->where('name', 'like', $like)));
                })
                ->latest()
                ->limit($limit)
                ->get()
                ->map(fn (HiringRequest $request): array => [
                    'type' => 'hiring_request',
                    'id' => $request->id,
                    'reference' => $request->reference,
                    'title' => $request->reference,
                    'subtitle' => $workspace->name,
                    'status' => $this->value($request->status),
                    'created_at' => $request->created_at,
                ]);
        }

        $talents = collect();
        if ($this->access->allows($member, ClientPermissionEnum::MARKETPLACE_VIEW->value)) {
            $talents = $this->marketplace->list($user, $workspace, [
                'search' => $term,
                'per_page' => $limit,
            ])['paginator']->getCollection();
        }

        $companies = collect();
        if (str_contains(mb_strtolower($workspace->name), mb_strtolower($term))) {
            $companies->push([
                'type' => 'workspace',
                'id' => $workspace->id,
                'name' => $workspace->name,
            ]);
        }

        return [
            'query' => $term,
            'requests' => $requests,
            'talents' => $talents,
            'companies' => $companies,
        ];
    }

    private function value(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
