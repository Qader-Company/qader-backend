<?php

namespace App\Modules\V1\Website\Presentation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminHiringSupportRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $country = $this->country;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone_country_code' => $this->phone_country_code,
            'phone_number' => $this->phone_number,
            'country_id' => $this->country_id,
            'country' => $country === null ? null : [
                'id' => $country->id,
                'name' => $country->name,
                'code' => $country->code,
            ],
            'description' => $this->description,
            'created_at' => $this->created_at,
        ];
    }
}
