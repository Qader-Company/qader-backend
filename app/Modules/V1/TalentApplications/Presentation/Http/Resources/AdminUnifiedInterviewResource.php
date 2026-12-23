<?php

namespace App\Modules\V1\TalentApplications\Presentation\Http\Resources;

use App\Modules\V1\HiringRequests\Domain\Models\HiringInterview;
use App\Modules\V1\HiringRequests\Presentation\Http\Resources\HiringInterviewResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminUnifiedInterviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        if (! $this->resource instanceof HiringInterview) {
            $interview = (new InterviewResource($this->resource))->resolve($request);
            $interview['interview_type'] = $interview['type'];
            $interview['type'] = 'talent_application';

            return $interview;
        }

        $interview = (new HiringInterviewResource($this->resource))->resolve($request);
        $item = $this->resource->item;
        $talent = $item?->talent;
        $user = $talent?->user;

        return [
            'id' => $this->resource->id,
            'type' => 'hiring_request',
            'interview_type' => 'hiring',
            'status' => $interview['status'],
            'status_label' => $interview['status_label'],
            'request_item_id' => $item?->id,
            'hiring_request' => [
                'id' => $item?->hiringRequest?->id,
                'reference' => $item?->hiringRequest?->reference,
                'workspace' => $item?->hiringRequest?->workspace === null ? null : [
                    'id' => $item->hiringRequest->workspace->id,
                    'name' => $item->hiringRequest->workspace->name,
                ],
                'talent' => [
                    'id' => $talent?->id,
                    'talent_code' => $talent?->talent_code,
                    'full_name' => trim(($user?->first_name ?? '').' '.($user?->last_name ?? '')),
                    'email' => $user?->email,
                    'job_title' => $item?->jobTitle === null ? null : [
                        'id' => $item->jobTitle->id,
                        'name' => $item->jobTitle->name,
                    ],
                ],
            ],
            'start' => $interview['start'],
            'end' => $interview['end'],
            'duration_minutes' => $interview['duration_minutes'],
            'meeting_url' => $interview['meeting_url'],
            'can_join' => $interview['can_join'],
            'available_actions' => $interview['available_actions'],
            'created_at' => $this->resource->created_at,
        ];
    }
}
