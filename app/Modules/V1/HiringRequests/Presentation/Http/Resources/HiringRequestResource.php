<?php

namespace App\Modules\V1\HiringRequests\Presentation\Http\Resources;

use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestItemStatusEnum;
use App\Modules\V1\TalentApplications\Presentation\Http\Resources\AdminSummaryResource;
use App\Support\ApiMetadata\EnumLabel;
use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class HiringRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $items = $this->relationLoaded('items') ? $this->items : collect();
        $isAdmin = str_contains((string) $request->route()?->uri(), '/admin/');

        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'status' => $this->status instanceof BackedEnum ? $this->status->value : $this->status,
            'status_label' => EnumLabel::for($this->status, 'hiring_request_statuses'),
            'workspace' => $this->relationLoaded('workspace') ? [
                'id' => $this->workspace->id,
                'name' => $this->workspace->name,
            ] : null,
            ...($isAdmin ? [
                'client' => $this->relationLoaded('createdByMember') && $this->createdByMember?->client?->user !== null ? [
                    'id' => $this->createdByMember->client->id,
                    'full_name' => trim($this->createdByMember->client->user->first_name.' '.$this->createdByMember->client->user->last_name),
                    'email' => $this->createdByMember->client->user->email,
                    'phone_country_code' => $this->createdByMember->client->phone_country_code,
                    'phone_number' => $this->createdByMember->client->phone_number,
                ] : null,
            ] : []),
            'assigned_admin' => $this->assignedAdmin === null ? null : new AdminSummaryResource($this->assignedAdmin),
            'items_count' => isset($this->items_count) ? (int) $this->items_count : $items->count(),
            'progress' => $this->progress($items),
            'status_counts' => $items->isEmpty()
                ? (object) []
                : $items->groupBy(fn ($item) => $item->status instanceof BackedEnum ? $item->status->value : $item->status)
                    ->map->count(),
            'totals_by_currency' => $this->totals_by_currency ?? ($items->isEmpty() ? [] : $items
                ->filter(fn ($item) => $item->latestOffer?->currency !== null)
                ->groupBy(fn ($item) => $item->latestOffer->currency->code)
                ->map(fn ($currencyItems, string $code): array => [
                    'currency' => $code,
                    'amount' => (string) $currencyItems->sum(fn ($item) => (float) $item->latestOffer->salary_amount),
                ])->values()),
            'items' => HiringRequestItemResource::collection($this->whenLoaded('items')),
            'available_actions' => $this->available_actions ?? [],
            'activity' => $isAdmin && $this->relationLoaded('events')
                ? $this->events->map(fn ($event): array => [
                    'id' => $event->id,
                    'action' => $event->action,
                    'data' => $event->data,
                    'actor' => $event->actor === null ? null : [
                        'id' => $event->actor->id,
                        'full_name' => trim($event->actor->first_name.' '.$event->actor->last_name),
                    ],
                    'created_at' => $event->created_at,
                ])->values()
                : null,
            'submitted_at' => $this->submitted_at,
            'started_at' => $this->started_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    private function progress($items): int
    {
        $itemsCount = isset($this->items_count) ? (int) $this->items_count : $items->count();
        if ($itemsCount === 0) {
            return 0;
        }

        $finalizedItemsCount = isset($this->finalized_items_count)
            ? (int) $this->finalized_items_count
            : $items->filter(function ($item): bool {
                $status = $item->status instanceof HiringRequestItemStatusEnum
                    ? $item->status
                    : HiringRequestItemStatusEnum::tryFrom((string) $item->status);

                return $status?->isFinal() ?? false;
            })->count();

        return (int) round(($finalizedItemsCount / $itemsCount) * 100);
    }
}
