<?php

namespace App\Modules\V1\Workspaces\Application\Services;

use App\Modules\V1\AccessControl\Application\Services\WorkspaceAccessService;
use App\Modules\V1\AccessControl\Domain\Models\WorkspaceRole;
use App\Modules\V1\Clients\Domain\Models\Client;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequest;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestItem;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestItemStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestStatusEnum;
use App\Modules\V1\HiringRequests\Presentation\Http\Resources\HiredTalentResource;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use App\Modules\V1\Workspaces\Domain\Models\WorkspaceMember;
use App\Modules\V1\Workspaces\Domain\ValueObjects\WorkspaceMemberStatusEnum;
use App\Support\ApiMetadata\EnumLabel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class WorkspaceService
{
    public function __construct(private readonly WorkspaceAccessService $access) {}

    public function list(User $user)
    {
        $client = $this->client($user);

        return Workspace::query()->whereHas('members', fn ($q) => $q->where('client_id', $client->id)->where('status', 'active'))
            ->with(['industries.translations', 'professionalFields.translations', 'country.translations', 'city.translations', 'socialLinks', 'media'])->withCount(['members' => fn ($q) => $q->where('status', 'active')])->latest()->get();
    }

    public function create(User $user, array $data): Workspace
    {
        $client = $this->client($user);
        $logo = Arr::pull($data, 'logo');
        $taxCard = Arr::pull($data, 'tax_card');
        $links = Arr::pull($data, 'social_links', []);
        $industryIds = Arr::pull($data, 'industry_ids');
        $professionalFieldIds = Arr::pull($data, 'professional_field_ids');

        return DB::transaction(function () use ($client, $data, $logo, $taxCard, $links, $industryIds, $professionalFieldIds) {
            $workspace = Workspace::query()->create(['owner_client_id' => $client->id, ...$data]);
            $workspace->industries()->sync($industryIds);
            $workspace->professionalFields()->sync($professionalFieldIds);
            $member = WorkspaceMember::query()->create(['workspace_id' => $workspace->id, 'client_id' => $client->id, 'status' => WorkspaceMemberStatusEnum::ACTIVE, 'joined_at' => now()]);
            $owner = WorkspaceRole::query()->create(['workspace_id' => $workspace->id, 'key' => 'owner', 'name_en' => 'Owner', 'name_ar' => 'المالك', 'is_active' => true]);
            $member->roles()->attach($owner->id);
            $workspace->socialLinks()->createMany($links);
            if ($logo) {
                $workspace->addMedia($logo)->toMediaCollection('logo', 'public');
            }
            if ($taxCard) {
                $workspace->addMedia($taxCard)->toMediaCollection(Workspace::TAX_CARD_COLLECTION, 'local');
            }

            return $this->load($workspace);
        });
    }

    public function show(User $user, Workspace $workspace): Workspace
    {
        $this->access->authorize($user, $workspace, 'client.workspace.view');

        return $this->load($workspace);
    }

    public function update(User $user, Workspace $workspace, array $data): Workspace
    {
        $this->access->authorize($user, $workspace, 'client.workspace.update');
        $logo = Arr::pull($data, 'logo');
        $remove = (bool) Arr::pull($data, 'remove_logo', false);
        $taxCard = Arr::pull($data, 'tax_card');
        $removeTaxCard = (bool) Arr::pull($data, 'remove_tax_card', false);
        $hasLinks = array_key_exists('social_links', $data);
        $links = Arr::pull($data, 'social_links', []);
        $hasIndustries = array_key_exists('industry_ids', $data);
        $industryIds = Arr::pull($data, 'industry_ids', []);
        $hasProfessionalFields = array_key_exists('professional_field_ids', $data);
        $professionalFieldIds = Arr::pull($data, 'professional_field_ids', []);

        if (array_key_exists('country_id', $data) && ! array_key_exists('city_id', $data)) {
            $data['city_id'] = null;
        }

        return DB::transaction(function () use ($workspace, $data, $logo, $remove, $taxCard, $removeTaxCard, $hasLinks, $links, $hasIndustries, $industryIds, $hasProfessionalFields, $professionalFieldIds) {
            $workspace->update($data);
            if ($hasIndustries) {
                $workspace->industries()->sync($industryIds);
            }
            if ($hasProfessionalFields) {
                $workspace->professionalFields()->sync($professionalFieldIds);
            }
            if ($hasLinks) {
                $workspace->socialLinks()->delete();
                $workspace->socialLinks()->createMany($links ?? []);
            }
            if ($remove) {
                $workspace->clearMediaCollection('logo');
            }
            if ($logo) {
                $workspace->addMedia($logo)->toMediaCollection('logo', 'public');
            }
            if ($removeTaxCard) {
                $workspace->clearMediaCollection(Workspace::TAX_CARD_COLLECTION);
            }
            if ($taxCard) {
                $workspace->addMedia($taxCard)->toMediaCollection(Workspace::TAX_CARD_COLLECTION, 'local');
            }

            return $this->load($workspace->refresh());
        });
    }

    public function taxCard(User $user, Workspace $workspace): Media
    {
        $this->access->authorize($user, $workspace, 'client.workspace.view');

        return $workspace->getFirstMedia(Workspace::TAX_CARD_COLLECTION)
            ?? throw (new ModelNotFoundException)->setModel(Media::class);
    }

    public function dashboard(User $user, Workspace $workspace): array
    {
        $this->access->authorize($user, $workspace, 'client.dashboard.view');

        $activeHiringRequests = $workspace->hiringRequests()
            ->whereIn('status', [HiringRequestStatusEnum::PENDING->value, HiringRequestStatusEnum::ACTIVE->value])
            ->count();
        $recentHiringRequests = $workspace->hiringRequests()
            ->with(['items.jobTitle', 'items.talent.professionalField.translations', 'items.latestOffer'])
            ->withCount('items')
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn (HiringRequest $request): array => [
                'id' => $request->id,
                'reference' => $request->reference,
                'status' => $request->status->value,
                'status_label' => EnumLabel::for($request->status, 'hiring_request_statuses'),
                'items_count' => (int) $request->items_count,
                'progress' => $this->hiringProgress($request),
                'positions' => $request->items->map(function (HiringRequestItem $item): array {
                    $field = $item->talent?->professionalField;

                    return [
                        'item_id' => $item->id,
                        'job_title' => $item->jobTitle === null ? null : [
                            'id' => $item->jobTitle->id,
                            'name' => $item->jobTitle->name,
                        ],
                        'professional_field' => $field === null ? null : [
                            'id' => $field->id,
                            'slug' => $field->slug,
                            'name' => $field->name,
                        ],
                        'work_mode' => $item->latestOffer?->work_mode?->value,
                    ];
                })->values(),
                'created_at' => $request->created_at,
            ])->values();

        $team = HiringRequestItem::query()
            ->where('status', HiringRequestItemStatusEnum::ACCEPTED->value)
            ->whereHas('hiringRequest', fn ($query) => $query
                ->where('workspace_id', $workspace->id)
                ->where('status', HiringRequestStatusEnum::COMPLETED->value)
                ->whereHas('completedEvent'))
            ->with([
                'talent.user',
                'talent.residenceCountry.translations',
                'talent.residenceCity.translations',
                'jobTitle',
                'latestOffer.currency.translations',
                'hiringRequest.workspace',
                'hiringRequest.completedEvent.actor',
            ])
            ->latest()
            ->limit(4)
            ->get();

        return [
            'workspace_id' => $workspace->id,
            'team_members' => $workspace->members()->where('status', WorkspaceMemberStatusEnum::ACTIVE->value)->count(),
            'active_hiring_requests' => $activeHiringRequests,
            'active_contracts' => $team->count(),
            'active_projects' => 0,
            'recent_hiring_requests' => $recentHiringRequests,
            'team' => $team->map(fn (HiringRequestItem $item): array => (new HiredTalentResource($item))->resolve())->values(),
            'projects' => [],
        ];
    }

    private function hiringProgress(HiringRequest $request): int
    {
        $total = $request->items->count();
        if ($total === 0) {
            return 0;
        }

        return (int) round(($request->items->filter(
            fn (HiringRequestItem $item): bool => $item->status->isFinal(),
        )->count() / $total) * 100);
    }

    private function client(User $user): Client
    {
        $client = $user->loadMissing('client')->client;
        if (! $client) {
            throw new AuthorizationException(__('workspaces.client_required'));
        }

        return $client;
    }

    private function load(Workspace $workspace): Workspace
    {
        return $workspace->load(['industries.translations', 'professionalFields.translations', 'country.translations', 'city.translations', 'socialLinks', 'media'])->loadCount(['members' => fn ($q) => $q->where('status', 'active')]);
    }
}
