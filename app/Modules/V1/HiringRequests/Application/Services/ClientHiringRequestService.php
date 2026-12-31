<?php

namespace App\Modules\V1\HiringRequests\Application\Services;

use App\Modules\V1\AccessControl\Application\Services\WorkspaceAccessService;
use App\Modules\V1\AccessControl\Domain\ValueObjects\ClientPermissionEnum;
use App\Modules\V1\ContractTypes\Domain\Models\ContractType;
use App\Modules\V1\Currencies\Domain\Models\Currency;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequest;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestItem;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringContractTypeEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringOfferPartyEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringOfferStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestItemStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestStatusEnum;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use App\Modules\V1\Workspaces\Domain\Models\WorkspaceTalentSelection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClientHiringRequestService
{
    private const RELATIONS = [
        'workspace',
        'assignedAdmin.user',
        'items.talent.jobTitle',
        'items.talent.expectedCurrency.translations',
        'items.contractType',
        'items.jobTitle',
        'items.latestOffer.currency.translations',
        'items.latestOffer.sentByAdmin.user',
        'items.offers.currency.translations',
        'items.offers.sentByAdmin.user',
        'items.interview',
        'items.events.actor',
        'items.hiringRequest.workspace.media',
        'items.hiringRequest.workspace.industries.translations',
        'items.hiringRequest.workspace.city.translations',
        'items.hiringRequest.workspace.country.translations',
    ];

    public function __construct(
        private readonly WorkspaceAccessService $access,
        private readonly ContractConfigurationResolver $contracts,
        private readonly HiringRuntimeSettings $settings,
        private readonly HiringEventRecorder $events,
    ) {}

    public function paginate(User $user, Workspace $workspace, array $filters): LengthAwarePaginator
    {
        $this->access->authorize($user, $workspace, ClientPermissionEnum::HIRING_REQUESTS_VIEW->value);

        $paginator = HiringRequest::query()
            ->where('workspace_id', $workspace->id)
            ->with(['assignedAdmin.user'])
            ->withCount([
                'items',
                'items as finalized_items_count' => fn (Builder $query) => $query->whereIn('status', [
                    HiringRequestItemStatusEnum::ACCEPTED->value,
                    HiringRequestItemStatusEnum::REJECTED->value,
                    HiringRequestItemStatusEnum::CANCELLED->value,
                    HiringRequestItemStatusEnum::COMPLETED->value,
                ]),
            ])
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['search'] ?? null, function (Builder $query, string $search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $match) => $match
                    ->where('reference', 'like', $like)
                    ->orWhereHas('items.jobTitle', fn (Builder $title) => $title->where('name', 'like', $like)));
            })
            ->when($filters['date_from'] ?? null, fn (Builder $query, string $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn (Builder $query, string $date) => $query->whereDate('created_at', '<=', $date))
            ->latest()
            ->paginate((int) ($filters['per_page'] ?? 15));
        $paginator->getCollection()->load('items.latestOffer.currency');
        $paginator->getCollection()->each(fn (HiringRequest $request) => $request
            ->setAttribute('totals_by_currency', $this->totalsByCurrency($request))
            ->setAttribute('available_actions', ['view'])
            ->unsetRelation('items'));

        return $paginator;
    }

    private function totalsByCurrency(HiringRequest $request): array
    {
        return $request->items
            ->filter(fn (HiringRequestItem $item): bool => $item->latestOffer?->currency !== null
                && ! in_array($item->status, [
                    HiringRequestItemStatusEnum::REJECTED,
                    HiringRequestItemStatusEnum::CANCELLED,
                ], true))
            ->groupBy(fn (HiringRequestItem $item): string => $item->latestOffer->currency->code)
            ->map(fn ($currencyItems, string $code): array => [
                'currency' => $code,
                'amount' => (string) $currencyItems->sum(
                    fn (HiringRequestItem $item): float => (float) $item->latestOffer->salary_amount,
                ),
            ])
            ->values()
            ->all();
    }

    public function submitDirect(User $user, Workspace $workspace, array $data): HiringRequest
    {
        $member = $this->access->authorize($user, $workspace, ClientPermissionEnum::HIRING_REQUESTS_MANAGE->value);

        return DB::transaction(function () use ($user, $workspace, $member, $data): HiringRequest {
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            $talentIds = collect($data['items'])->pluck('talent_id')->all();
            WorkspaceTalentSelection::query()
                ->where('workspace_id', $workspace->id)
                ->whereIn('talent_id', $talentIds)
                ->lockForUpdate()
                ->get();
            $talents = $this->selectedEligibleTalents($workspace, $talentIds);
            $contractTypes = $this->activeContractTypes($data['items']);
            $currencies = Currency::query()
                ->where('is_active', true)
                ->whereIn('id', collect($data['items'])->pluck('currency_id')->unique())
                ->get()
                ->keyBy('id');
            $submittedAt = now();
            $request = HiringRequest::query()->create([
                'workspace_id' => $workspace->id,
                'created_by_member_id' => $member->id,
                'status' => HiringRequestStatusEnum::PENDING,
                'submitted_at' => $submittedAt,
            ]);
            $this->ensureNoBlockingRequests($request, $talentIds);

            foreach ($data['items'] as $index => $dataItem) {
                $talent = $talents->get($dataItem['talent_id']);
                $contractType = $contractTypes->get($dataItem['contract_type']);
                $resolved = $this->contracts->resolve(
                    $contractType,
                    $talent,
                    $workspace,
                    (float) $dataItem['salary_amount'],
                    "items.{$index}",
                    $currencies->get($dataItem['currency_id']),
                );
                $item = $request->items()->create([
                    'talent_id' => $talent->id,
                    'job_title_id' => $talent->job_title_id,
                    'contract_type' => $dataItem['contract_type'],
                    'contract_type_id' => $resolved['contract_type_id'],
                    'contract_configuration_snapshot' => $resolved['snapshot'],
                    'interview_required' => $dataItem['interview_required'],
                    'status' => HiringRequestItemStatusEnum::PENDING,
                ]);
                $item->offers()->create([
                    ...$resolved['offer'],
                    'proposed_by' => HiringOfferPartyEnum::CLIENT,
                    'status' => HiringOfferStatusEnum::PENDING,
                ]);
            }

            WorkspaceTalentSelection::query()
                ->where('workspace_id', $workspace->id)
                ->whereIn('talent_id', $talentIds)
                ->delete();
            $this->event($request, $user, 'submitted', ['submitted_at' => $submittedAt]);

            $result = $this->load($request);
            $result->setAttribute('available_actions', ['view']);

            return $result;
        });
    }

    public function show(User $user, Workspace $workspace, int $requestId): HiringRequest
    {
        $this->access->authorize($user, $workspace, ClientPermissionEnum::HIRING_REQUESTS_VIEW->value);
        $request = $this->findInWorkspace($workspace, $requestId);
        $request->setAttribute('available_actions', ['view']);

        return $request;
    }

    public function sendReplacementOffer(
        User $user,
        Workspace $workspace,
        int $rejectedItemId,
        array $data,
    ): HiringRequestItem {
        $this->access->authorize($user, $workspace, ClientPermissionEnum::HIRING_REQUESTS_MANAGE->value);

        return DB::transaction(function () use ($user, $workspace, $rejectedItemId, $data): HiringRequestItem {
            $rejectedItem = HiringRequestItem::query()
                ->whereHas('hiringRequest', fn (Builder $request) => $request
                    ->where('workspace_id', $workspace->id)
                    ->where('status', HiringRequestStatusEnum::ACTIVE->value))
                ->with(['hiringRequest', 'latestOffer', 'talent'])
                ->lockForUpdate()
                ->findOrFail($rejectedItemId);

            if ($rejectedItem->status !== HiringRequestItemStatusEnum::REJECTED || $rejectedItem->latestOffer === null) {
                throw ValidationException::withMessages([
                    'item' => [__('hiring.replacement_not_available')],
                ]);
            }

            $talent = $this->eligibleReplacementTalent($rejectedItem, (int) $data['talent_id']);
            $usePrevious = (bool) $data['use_previous_offer'];
            $contractTypeValue = $usePrevious
                ? $rejectedItem->contract_type->value
                : (string) $data['contract_type'];
            $salary = $usePrevious
                ? (float) $rejectedItem->latestOffer->salary_amount
                : (float) $data['salary_amount'];
            $interviewRequired = $usePrevious
                ? (bool) $rejectedItem->interview_required
                : (bool) $data['interview_required'];
            $contractType = ContractType::query()
                ->where('type', $contractTypeValue)
                ->where('is_active', true)
                ->with(['benefits', 'terms', 'feeOverrides'])
                ->first();

            if ($contractType === null) {
                throw ValidationException::withMessages([
                    'contract_type' => [__('hiring.contract_type_inactive')],
                ]);
            }

            $resolved = $this->contracts->resolve($contractType, $talent, $workspace, $salary);
            if ($usePrevious && (int) $talent->expected_currency_id !== (int) $rejectedItem->latestOffer->currency_id) {
                throw ValidationException::withMessages([
                    'use_previous_offer' => [__('hiring.replacement_currency_mismatch')],
                ]);
            }
            $offerTerms = $usePrevious
                ? [
                    'salary_amount' => $rejectedItem->latestOffer->salary_amount,
                    'currency_id' => $rejectedItem->latestOffer->currency_id,
                    'work_type' => $rejectedItem->latestOffer->work_type,
                    'work_mode' => $rejectedItem->latestOffer->work_mode,
                    'work_start_day' => $rejectedItem->latestOffer->work_start_day,
                    'work_end_day' => $rejectedItem->latestOffer->work_end_day,
                    'work_start_time' => $rejectedItem->latestOffer->work_start_time,
                    'work_end_time' => $rejectedItem->latestOffer->work_end_time,
                    'hybrid_work_days' => $rejectedItem->latestOffer->hybrid_work_days,
                    'work_hours' => $rejectedItem->latestOffer->work_hours,
                    'notice_period_days' => $rejectedItem->latestOffer->notice_period_days,
                    'work_location' => $rejectedItem->latestOffer->work_location,
                    'work_latitude' => $rejectedItem->latestOffer->work_latitude,
                    'work_longitude' => $rejectedItem->latestOffer->work_longitude,
                ]
                : $resolved['offer'];
            $newItem = $rejectedItem->hiringRequest->items()->create([
                'talent_id' => $talent->id,
                'job_title_id' => $talent->job_title_id,
                'contract_type' => HiringContractTypeEnum::from($contractTypeValue),
                'contract_type_id' => $usePrevious ? $rejectedItem->contract_type_id : $resolved['contract_type_id'],
                'contract_configuration_snapshot' => $usePrevious
                    ? $rejectedItem->contract_configuration_snapshot
                    : $resolved['snapshot'],
                'interview_required' => $interviewRequired,
                'status' => HiringRequestItemStatusEnum::OFFER,
            ]);
            $sentAt = now();
            $offer = $newItem->offers()->create([
                ...$offerTerms,
                'proposed_by' => HiringOfferPartyEnum::CLIENT,
                'status' => HiringOfferStatusEnum::PENDING,
                'sent_at' => $sentAt,
                'response_due_at' => $sentAt->copy()->addHours($this->settings->offerResponseHours()),
            ]);
            $this->events->record($newItem, $user, 'offer_sent', [
                'offer_id' => $offer->id,
                'replacement_of_item_id' => $rejectedItem->id,
                'use_previous_offer' => $usePrevious,
                'proposed_by' => HiringOfferPartyEnum::CLIENT->value,
                'response_due_at' => $offer->response_due_at,
            ]);

            return $newItem->load([
                'hiringRequest.workspace.media',
                'hiringRequest.workspace.industries.translations',
                'hiringRequest.workspace.city.translations',
                'hiringRequest.workspace.country.translations',
                'talent.jobTitle', 'talent.user', 'talent.expectedCurrency.translations', 'jobTitle', 'contractType',
                'latestOffer.currency.translations', 'latestOffer.sentByAdmin.user',
                'offers.currency.translations', 'offers.sentByAdmin.user', 'interview', 'events.actor',
            ]);
        });
    }

    private function eligibleReplacementTalent(
        HiringRequestItem $rejectedItem,
        int $talentId,
    ): Talent {
        return Talent::query()
            ->whereKey($talentId)
            ->whereKeyNot($rejectedItem->talent_id)
            ->where('job_title_id', $rejectedItem->job_title_id)
            ->where('is_profile_active', true)
            ->whereHas('user', fn (Builder $query) => $query->where('is_active', true))
            ->whereHas('applications', fn (Builder $query) => $query->where('status', TalentApplicationStatusEnum::ACCEPTED->value))
            ->whereDoesntHave('blacklistEntries', fn (Builder $query) => $query->whereNull('removed_at'))
            ->whereDoesntHave('hiringRequestItems', fn (Builder $items) => $items
                ->whereHas('hiringRequest', fn (Builder $request) => $request
                    ->whereIn('status', [
                        HiringRequestStatusEnum::PENDING->value,
                        HiringRequestStatusEnum::ACTIVE->value,
                        HiringRequestStatusEnum::COMPLETED->value,
                    ])))
            ->with(['jobTitle', 'expectedCurrency', 'professionalField'])
            ->firstOrFail();
    }

    private function selectedEligibleTalents(Workspace $workspace, array $talentIds)
    {
        $selectedCount = WorkspaceTalentSelection::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('talent_id', $talentIds)
            ->count();
        if ($selectedCount !== count(array_unique($talentIds))) {
            throw ValidationException::withMessages(['items' => [__('hiring.talent_not_selected')]]);
        }

        $talents = Talent::query()
            ->whereIn('id', $talentIds)
            ->with(['jobTitle', 'expectedCurrency', 'professionalField'])
            ->whereNotNull('job_title_id')
            ->whereHas('user', fn (Builder $query) => $query->where('is_active', true))
            ->whereHas('applications', fn (Builder $query) => $query->where('status', TalentApplicationStatusEnum::ACCEPTED->value))
            ->whereDoesntHave('blacklistEntries', fn (Builder $query) => $query->whereNull('removed_at'))
            ->whereDoesntHave('hiringRequestItems', fn (Builder $items) => $items
                ->whereHas('hiringRequest', fn (Builder $request) => $request
                    ->whereIn('status', [
                        HiringRequestStatusEnum::PENDING->value,
                        HiringRequestStatusEnum::ACTIVE->value,
                        HiringRequestStatusEnum::COMPLETED->value,
                    ])))
            ->get()
            ->keyBy('id');
        if ($talents->count() !== count(array_unique($talentIds))) {
            throw ValidationException::withMessages(['items' => [__('hiring.talent_not_eligible')]]);
        }

        return $talents;
    }

    private function activeContractTypes(array $items)
    {
        $types = collect($items)->pluck('contract_type')->unique()->values();
        $contractTypes = ContractType::query()
            ->where('is_active', true)
            ->whereIn('type', $types)
            ->with(['benefits', 'terms', 'feeOverrides'])
            ->get()
            ->keyBy(fn (ContractType $contractType): string => $contractType->type->value);

        if ($contractTypes->count() !== $types->count()) {
            throw ValidationException::withMessages(['items' => [__('hiring.contract_type_inactive')]]);
        }

        return $contractTypes;
    }

    private function ensureNoBlockingRequests(HiringRequest $request, array $talentIds): void
    {
        $exists = HiringRequestItem::query()
            ->whereIn('talent_id', $talentIds)
            ->where('hiring_request_id', '!=', $request->id)
            ->whereHas('hiringRequest', fn (Builder $query) => $query
                ->whereIn('status', [
                    HiringRequestStatusEnum::PENDING->value,
                    HiringRequestStatusEnum::ACTIVE->value,
                    HiringRequestStatusEnum::COMPLETED->value,
                ]))
            ->lockForUpdate()
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['items' => [__('hiring.talent_has_active_request')]]);
        }
    }

    private function findInWorkspace(Workspace $workspace, int $requestId): HiringRequest
    {
        return HiringRequest::query()->where('workspace_id', $workspace->id)->with(self::RELATIONS)->findOrFail($requestId);
    }

    private function load(HiringRequest $request): HiringRequest
    {
        return $request->refresh()->load(self::RELATIONS);
    }

    private function event(HiringRequest $request, User $actor, string $action, array $data = []): void
    {
        $request->events()->create([
            'actor_user_id' => $actor->id,
            'action' => $action,
            'data' => $data === [] ? null : $data,
            'created_at' => now(),
        ]);
    }
}
