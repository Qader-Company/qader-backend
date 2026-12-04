<?php

namespace App\Modules\V1\Search\Application\Services;

use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestItem;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class TalentPortalSearchService
{
    /** @return array{query: string, requests: Collection, talents: Collection, companies: Collection} */
    public function search(User $user, string $term, int $limit): array
    {
        $talent = Talent::query()->where('user_id', $user->id)->firstOrFail();
        $term = trim($term);
        $like = '%'.addcslashes($term, '%_\\').'%';

        $requests = HiringRequestItem::query()
            ->where('talent_id', $talent->id)
            ->where(function (Builder $query) use ($like): void {
                $query->where('reference', 'like', $like)
                    ->orWhereHas('jobTitle', fn (Builder $jobTitle) => $jobTitle->where('name', 'like', $like))
                    ->orWhereHas('hiringRequest', fn (Builder $request) => $request
                        ->where('reference', 'like', $like)
                        ->orWhereHas('workspace', fn (Builder $workspace) => $workspace->where('name', 'like', $like)));
            })
            ->with(['jobTitle', 'hiringRequest.workspace'])
            ->latest()
            ->limit($limit)
            ->get()
            ->map(fn (HiringRequestItem $item): array => [
                'type' => 'hiring_request_item',
                'id' => $item->id,
                'hiring_request_id' => $item->hiring_request_id,
                'reference' => $item->reference,
                'title' => $item->jobTitle?->name,
                'subtitle' => $item->hiringRequest?->workspace?->name,
                'status' => $this->value($item->status),
                'created_at' => $item->created_at,
            ]);

        $companies = Workspace::query()
            ->where('name', 'like', $like)
            ->whereHas('hiringRequests.items', fn (Builder $items) => $items->where('talent_id', $talent->id))
            ->latest()
            ->limit($limit)
            ->get(['id', 'name'])
            ->map(fn (Workspace $workspace): array => [
                'type' => 'workspace',
                'id' => $workspace->id,
                'name' => $workspace->name,
            ]);

        return [
            'query' => $term,
            'requests' => $requests,
            'talents' => collect(),
            'companies' => $companies,
        ];
    }

    private function value(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
