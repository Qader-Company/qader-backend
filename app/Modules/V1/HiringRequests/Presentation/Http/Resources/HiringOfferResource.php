<?php

namespace App\Modules\V1\HiringRequests\Presentation\Http\Resources;

use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringOfferStatusEnum;
use App\Support\ApiMetadata\EnumLabel;
use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class HiringOfferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'proposed_by' => $this->value($this->proposed_by),
            'salary_amount' => $this->salary_amount,
            'currency' => $this->currency === null ? null : [
                'id' => $this->currency->id,
                'code' => $this->currency->code,
                'symbol' => $this->currency->symbol,
                'name' => $this->currency->name,
            ],
            'work_type' => $this->value($this->work_type),
            'work_mode' => $this->value($this->work_mode),
            'work_start_day' => $this->value($this->work_start_day),
            'work_end_day' => $this->value($this->work_end_day),
            'work_start_time' => $this->time($this->work_start_time),
            'work_end_time' => $this->time($this->work_end_time),
            'hybrid_work_days' => $this->hybrid_work_days,
            'work_hours' => $this->work_hours,
            'notice_period_days' => $this->notice_period_days,
            'work_location' => $this->work_location,
            'work_latitude' => $this->work_latitude,
            'work_longitude' => $this->work_longitude,
            'status' => $this->value($this->status),
            'status_label' => EnumLabel::for($this->status, 'hiring_offer_statuses'),
            'sent_at' => $this->sent_at,
            'response_due_at' => $this->response_due_at,
            'responded_at' => $this->responded_at,
            'start_date' => $this->status === HiringOfferStatusEnum::ACCEPTED
                && $this->responded_at !== null
                && $this->notice_period_days !== null
                ? $this->responded_at->copy()->addDays($this->notice_period_days)->toDateString()
                : null,
            'is_overdue' => $this->status === HiringOfferStatusEnum::PENDING
                && $this->response_due_at !== null
                && $this->response_due_at->isPast(),
            'closure_reason' => $this->status === HiringOfferStatusEnum::EXPIRED
                ? 'no_response'
                : null,
            'offered_by' => $this->sentByAdmin === null ? null : [
                'id' => $this->sentByAdmin->id,
                'full_name' => trim(
                    ($this->sentByAdmin->user?->first_name ?? '').' '.
                    ($this->sentByAdmin->user?->last_name ?? ''),
                ),
            ],
            'created_at' => $this->created_at,
        ];
    }

    private function value(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }

    private function time(?string $value): ?string
    {
        return $value !== null && preg_match('/^\d{2}:\d{2}$/', $value) === 1
            ? "{$value}:00"
            : $value;
    }
}
