<?php

namespace App\Modules\V1\HiringRequests\Presentation\Http\Resources;

use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class HiredTalentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $talent = $this->talent;
        $user = $talent?->user;
        $offer = $this->latestOffer;
        $completedAt = $this->hiringRequest?->completedEvent?->created_at;
        $startDate = $offer?->responded_at === null || $offer?->notice_period_days === null
            ? null
            : $offer->responded_at->copy()->addDays($offer->notice_period_days)->toDateString();

        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'talent' => [
                'id' => $talent?->id,
                'talent_code' => $talent?->talent_code,
                'full_name' => trim(($user?->first_name ?? '').' '.($user?->last_name ?? '')),
                'email' => $user?->email,
                'phone_country_code' => $talent?->phone_country_code,
                'phone_number' => $talent?->phone_number,
                'phone' => trim(($talent?->phone_country_code ?? '').' '.($talent?->phone_number ?? '')) ?: null,
                'linkedin_url' => $talent?->linkedin_url,
                'years_of_experience' => $talent?->years_of_experience,
                'seniority_level' => $this->enumValue($talent?->seniority_level),
                'location' => collect([$talent?->residenceCity?->name, $talent?->residenceCountry?->name])->filter()->implode(', ') ?: null,
            ],
            'job_title' => $this->jobTitle === null ? null : [
                'id' => $this->jobTitle->id,
                'name' => $this->jobTitle->name,
            ],
            'contract_type' => $this->enumValue($this->contract_type),
            'salary' => $offer === null ? null : [
                'amount' => $offer->salary_amount,
                'currency' => $offer->currency === null ? null : [
                    'id' => $offer->currency->id,
                    'code' => $offer->currency->code,
                    'symbol' => $offer->currency->symbol,
                    'name' => $offer->currency->name,
                ],
            ],
            'work' => $offer === null ? null : [
                'type' => $this->enumValue($offer->work_type),
                'mode' => $this->enumValue($offer->work_mode),
                'start_day' => $this->enumValue($offer->work_start_day),
                'end_day' => $this->enumValue($offer->work_end_day),
                'start_time' => $offer->work_start_time,
                'end_time' => $offer->work_end_time,
                'hours' => $offer->work_hours,
                'hybrid_work_days' => $offer->hybrid_work_days ?? [],
                'location' => $offer->work_location,
                'latitude' => $offer->work_latitude,
                'longitude' => $offer->work_longitude,
            ],
            'notice_period_days' => $offer?->notice_period_days,
            'contracted_at' => $completedAt,
            'start_date' => $startDate,
            'hiring_request' => [
                'id' => $this->hiringRequest?->id,
                'reference' => $this->hiringRequest?->reference,
            ],
            'workspace' => [
                'id' => $this->hiringRequest?->workspace?->id,
                'name' => $this->hiringRequest?->workspace?->name,
            ],
            'available_actions' => ['view'],
        ];
    }

    private function enumValue(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }
}
