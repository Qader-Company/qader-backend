<?php

namespace App\Modules\V1\HiringRequests\Presentation\Http\Resources;

use App\Modules\V1\AccessControl\Domain\ValueObjects\AdminPermissionEnum;
use App\Modules\V1\HiringRequests\Application\Services\HiringRuntimeSettings;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringInterviewStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringOfferPartyEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringOfferStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestItemStatusEnum;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Support\ApiMetadata\EnumLabel;
use App\Support\Http\Resources\ResolvesLocalizedResourceValues;
use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class HiringRequestItemResource extends JsonResource
{
    use ResolvesLocalizedResourceValues;

    public function toArray(Request $request): array
    {
        $isAdmin = $this->isAdminRequest($request);
        $talent = $this->talent;
        $user = $isAdmin ? $talent?->user : null;
        $isTalent = str_contains((string) $request->route()?->uri(), '/talent/');
        $isClient = str_contains((string) $request->route()?->uri(), '/client/');
        $workspace = $this->hiringRequest?->workspace;
        $offer = $this->latestOffer === null
            ? null
            : (new HiringOfferResource($this->latestOffer))->resolve($request);
        $noResponseLimit = app(HiringRuntimeSettings::class)->talentNoResponseLimit();
        $noResponseCount = (int) ($talent?->offer_no_response_count ?? 0);
        $cancellationEvent = $this->relationLoaded('events')
            ? $this->events->firstWhere('action', 'item_cancelled')
            : null;
        $holdEvent = $this->event('item_held');
        $rejectionEvent = $this->rejectionEvent();

        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'status' => $this->value($this->status),
            'status_label' => EnumLabel::for($this->status, 'hiring_request_item_statuses'),
            'contract_type' => $this->value($this->contract_type),
            'contract_configuration' => $this->contractConfiguration($isAdmin),
            'interview_required' => (bool) $this->interview_required,
            'company' => $workspace === null ? null : [
                'id' => $workspace->id,
                'name' => $workspace->name,
                'logo_url' => $workspace->getFirstMediaUrl('logo') ?: null,
                'industries' => $workspace->industries->map(fn ($industry): array => [
                    'id' => $industry->id,
                    'name' => $industry->name,
                ])->values(),
                'location' => collect([$workspace->city?->name, $workspace->country?->name])
                    ->filter()->implode(', ') ?: null,
                'website_url' => $workspace->website_url,
            ],
            'talent' => [
                'id' => $talent?->id,
                'talent_code' => $talent?->talent_code,
                'is_profile_active' => (bool) $talent?->is_profile_active,
                'job_title' => $this->jobTitle === null ? null : [
                    'id' => $this->jobTitle->id,
                    'name' => $this->jobTitle->name,
                ],
                ...($isClient ? $this->clientTalentProfile($talent) : []),
                ...($isAdmin ? [
                    'full_name' => trim(($user?->first_name ?? '').' '.($user?->last_name ?? '')),
                    'email' => $user?->email,
                    'phone_country_code' => $talent?->phone_country_code,
                    'phone_number' => $talent?->phone_number,
                    'seniority_level' => $this->value($talent?->seniority_level),
                    'years_of_experience' => $talent?->years_of_experience,
                    'notice_period_days' => $talent?->notice_period_days,
                ] : []),
            ],
            'offer' => $offer,
            'offers' => HiringOfferResource::collection($this->whenLoaded('offers')),
            'interview' => $this->whenLoaded('interview', fn () => new HiringInterviewResource($this->interview)),
            // whenLoaded() short-circuits to null for a null relation, so check the relation explicitly.
            'interview_status' => $this->when($this->resource->relationLoaded('interview'), fn () => $this->interviewStatus()),
            'interview_status_label' => $this->when($this->resource->relationLoaded('interview'), fn () => EnumLabel::for($this->interviewStatus(), 'hiring_interview_statuses')),
            'client_decision' => $this->value($this->client_decision),
            'client_decision_reason' => $this->client_decision_reason,
            'client_decided_at' => $this->client_decided_at,
            'talent_decision' => $this->value($this->talent_decision),
            'talent_decision_reason' => $this->talent_decision_reason,
            'talent_decided_at' => $this->talent_decided_at,
            'decision_due_at' => $this->decision_due_at,
            ...($isTalent ? [
                'remaining_no_response_chances' => max(0, $noResponseLimit - $noResponseCount),
                'no_response_warning' => [
                    'used' => $noResponseCount,
                    'maximum' => $noResponseLimit,
                    'remaining' => max(0, $noResponseLimit - $noResponseCount),
                ],
            ] : []),
            'available_actions' => $this->available_actions ?? $this->actions($request),
            'rejection_reason' => $this->rejection_reason,
            'rejected_by' => $this->actor($rejectionEvent),
            'rejected_at' => $rejectionEvent?->created_at,
            'hold_reason' => $this->hold_reason,
            'held_by' => $this->actor($holdEvent),
            'held_at' => $holdEvent?->created_at,
            'cancellation_reason' => $this->cancellation_reason,
            'cancelled_by' => $this->actor($cancellationEvent),
            'cancelled_at' => $cancellationEvent?->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function value(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }

    private function clientTalentProfile(?Talent $talent): array
    {
        $seniority = $this->value($talent?->seniority_level);
        $currency = $talent?->expectedCurrency;

        return [
            'seniority_level' => $seniority === null ? null : [
                'value' => $seniority,
                'label' => EnumLabel::for($seniority, 'seniority_levels'),
            ],
            'years_of_experience' => $talent?->years_of_experience,
            'gender' => $this->value($talent?->gender),
            'notice_period_days' => $talent?->notice_period_days,
            'willing_to_relocate' => $talent?->willing_to_relocate,
            'indicative_salary' => [
                'minimum' => $talent?->expected_salary_min === null ? null : (float) $talent->expected_salary_min,
                'maximum' => $talent?->expected_salary_max === null ? null : (float) $talent->expected_salary_max,
                'currency' => $currency === null ? null : [
                    'id' => $currency->id,
                    'code' => $currency->code,
                    'symbol' => $currency->symbol,
                    'name' => $currency->name,
                ],
            ],
        ];
    }

    private function contractConfiguration(bool $isAdmin): ?array
    {
        $configuration = $this->contract_configuration_snapshot;
        if ($configuration === null || $isAdmin) {
            return $configuration;
        }

        $configuration['name'] = $this->localizedTranslation($configuration['name'] ?? null);
        $configuration['description'] = $this->localizedTranslation($configuration['description'] ?? null);
        $configuration['benefits'] = array_map(function (array $benefit): array {
            $benefit['name'] = $this->localizedTranslation($benefit['name'] ?? null);

            return $benefit;
        }, $configuration['benefits'] ?? []);
        $configuration['terms'] = array_map(function (array $term): array {
            $term['content'] = $this->localizedTranslation($term['content'] ?? null);

            return $term;
        }, $configuration['terms'] ?? []);

        return $configuration;
    }

    private function actions(Request $request): array
    {
        $uri = (string) $request->route()?->uri();
        $portal = str_contains($uri, '/admin/') ? 'admin' : (str_contains($uri, '/client/') ? 'client' : 'talent');
        $status = $this->status;
        $actions = ['view'];

        if ($this->hiringRequest?->status?->value === 'completed') {
            return $actions;
        }

        if ($portal === 'talent') {
            if ($status === HiringRequestItemStatusEnum::OFFER
                && $this->latestOffer?->status === HiringOfferStatusEnum::PENDING
                && $this->latestOffer?->proposed_by === HiringOfferPartyEnum::CLIENT) {
                array_push($actions, 'accept_offer', 'reject_offer', 'counter_offer');
            }
            if ($this->decisionIsOpen() && $status === HiringRequestItemStatusEnum::INTERVIEW && $this->talent_decision === null) {
                $actions[] = 'submit_decision';
            }

            return $actions;
        }

        if ($portal === 'client') {
            if ($this->isOperational($status)) {
                if (! $this->hasExpiredOffer()) {
                    $actions[] = 'hold';
                }
                $actions[] = 'cancel';
            }
            if ($status === HiringRequestItemStatusEnum::ON_HOLD) {
                array_push($actions, 'resume', 'cancel');
            }
            if ($this->decision_due_at !== null && $status === HiringRequestItemStatusEnum::INTERVIEW && $this->client_decision === null) {
                $actions[] = 'submit_decision';
            }

            return array_values(array_unique($actions));
        }

        $user = $request->user();
        $responsible = (int) $this->hiringRequest?->assigned_admin_id === (int) $user?->admin?->id;
        if (! $responsible) {
            return $actions;
        }
        if ($user?->can(AdminPermissionEnum::HIRING_REQUESTS_HANDLE->value)) {
            if ($status === HiringRequestItemStatusEnum::OFFER
                && (($this->latestOffer?->status === HiringOfferStatusEnum::PENDING
                    && $this->latestOffer?->proposed_by === HiringOfferPartyEnum::TALENT)
                    || $this->latestOffer?->status === HiringOfferStatusEnum::EXPIRED)) {
                $actions[] = 'send_offer';
            }
            if ($status === HiringRequestItemStatusEnum::OFFER
                && $this->latestOffer?->status === HiringOfferStatusEnum::PENDING
                && $this->latestOffer?->proposed_by === HiringOfferPartyEnum::TALENT) {
                $actions[] = 'accept_counter_offer';
            }
            if ($status === HiringRequestItemStatusEnum::INTERVIEW
                && ! in_array($this->interview?->status, [HiringInterviewStatusEnum::CONFIRMED, HiringInterviewStatusEnum::IN_PROGRESS, HiringInterviewStatusEnum::COMPLETED], true)) {
                $actions[] = 'schedule_interview';
            }
            if ($this->isOperational($status)) {
                if (! $this->hasExpiredOffer()) {
                    $actions[] = 'hold';
                }
                $actions[] = 'cancel';
            }
            if ($status === HiringRequestItemStatusEnum::ON_HOLD) {
                array_push($actions, 'resume', 'cancel');
            }
        }
        if ($user?->can(AdminPermissionEnum::HIRING_REQUESTS_RESPOND_ON_BEHALF->value)) {
            if (
                $status === HiringRequestItemStatusEnum::OFFER
                && in_array($this->latestOffer?->status, [HiringOfferStatusEnum::PENDING, HiringOfferStatusEnum::EXPIRED], true)
            ) {
                $actions[] = 'respond_to_offer_on_behalf';
            }
            if ($status === HiringRequestItemStatusEnum::INTERVIEW
                && $this->interview?->status === HiringInterviewStatusEnum::AWAITING_RESPONSES) {
                $actions[] = 'respond_to_interview_on_behalf';
            }
            if ($this->decision_due_at !== null && in_array($status, [HiringRequestItemStatusEnum::INTERVIEW, HiringRequestItemStatusEnum::REJECTED, HiringRequestItemStatusEnum::ACCEPTED], true)) {
                $actions[] = 'manage_decisions_on_behalf';
            }
        }

        return array_values(array_unique($actions));
    }

    /**
     * The interview record is created only when the admin schedules it, so an item in the
     * interview stage without a record is reported as `awaiting_scheduling`.
     */
    private function interviewStatus(): ?string
    {
        if ($this->interview !== null) {
            return $this->value($this->interview->status);
        }

        return $this->status === HiringRequestItemStatusEnum::INTERVIEW ? 'awaiting_scheduling' : null;
    }

    private function isOperational(HiringRequestItemStatusEnum $status): bool
    {
        return ! in_array($status, [
            HiringRequestItemStatusEnum::PENDING,
            HiringRequestItemStatusEnum::ON_HOLD,
            HiringRequestItemStatusEnum::REJECTED, HiringRequestItemStatusEnum::CANCELLED,
            HiringRequestItemStatusEnum::COMPLETED,
        ], true);
    }

    private function hasExpiredOffer(): bool
    {
        return $this->status === HiringRequestItemStatusEnum::OFFER
            && ($this->latestOffer?->status === HiringOfferStatusEnum::EXPIRED
                || ($this->latestOffer?->status === HiringOfferStatusEnum::PENDING
                    && $this->latestOffer->response_due_at?->isPast() === true));
    }

    private function decisionIsOpen(): bool
    {
        return $this->decision_due_at !== null && now()->lte($this->decision_due_at);
    }

    private function event(string $action): mixed
    {
        if (! $this->relationLoaded('events')) {
            return null;
        }

        return $this->events->firstWhere('action', $action);
    }

    private function rejectionEvent(): mixed
    {
        if (! $this->relationLoaded('events')) {
            return null;
        }

        return $this->events->first(function ($event): bool {
            if ($event->action === 'offer_rejected') {
                return true;
            }

            return in_array($event->action, [
                'offer_responded_on_behalf',
                'decision_recorded',
                'decision_recorded_on_behalf',
            ], true) && data_get($event->data, 'decision') === 'rejected';
        });
    }

    private function actor(mixed $event): ?array
    {
        if ($event?->actor === null) {
            return null;
        }

        return [
            'id' => $event->actor->id,
            'full_name' => trim($event->actor->first_name.' '.$event->actor->last_name),
        ];
    }
}
