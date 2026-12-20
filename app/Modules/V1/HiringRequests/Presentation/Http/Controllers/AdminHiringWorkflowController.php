<?php

namespace App\Modules\V1\HiringRequests\Presentation\Http\Controllers;

use App\Facades\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\V1\HiringRequests\Application\Services\AdminHiringRequestActor;
use App\Modules\V1\HiringRequests\Application\Services\HiringDecisionWorkflow;
use App\Modules\V1\HiringRequests\Application\Services\HiringInterviewWorkflow;
use App\Modules\V1\HiringRequests\Application\Services\HiringItemControlWorkflow;
use App\Modules\V1\HiringRequests\Application\Services\HiringOfferWorkflow;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringDecisionEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringInterviewResponseEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringOfferStatusEnum;
use App\Modules\V1\HiringRequests\Presentation\Http\Requests\NegotiateHiringOfferSalaryRequest;
use App\Modules\V1\HiringRequests\Presentation\Http\Requests\RespondToHiringInterviewOnBehalfRequest;
use App\Modules\V1\HiringRequests\Presentation\Http\Requests\RespondToHiringOfferOnBehalfRequest;
use App\Modules\V1\HiringRequests\Presentation\Http\Resources\HiringInterviewResource;
use App\Modules\V1\HiringRequests\Presentation\Http\Resources\HiringRequestItemResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @group Admin
 *
 * @subgroup Hiring Requests
 */
class AdminHiringWorkflowController extends Controller
{
    public function sendOffer(NegotiateHiringOfferSalaryRequest $request, int $item, AdminHiringRequestActor $actors, HiringOfferWorkflow $workflow): JsonResponse
    {
        return ApiResponse::updated(new HiringRequestItemResource($workflow->sendClientOffer($request->user(), $actors->resolve($request->user()), $item, $request->validated())), __('hiring.offer_sent'));
    }

    public function acceptCounterOffer(Request $request, int $item, AdminHiringRequestActor $actors, HiringOfferWorkflow $workflow): JsonResponse
    {
        return ApiResponse::updated(
            new HiringRequestItemResource($workflow->acceptTalentCounter($request->user(), $actors->resolve($request->user()), $item)),
            __('hiring.counter_offer_accepted'),
        );
    }

    public function respondOnBehalf(RespondToHiringOfferOnBehalfRequest $request, int $item, AdminHiringRequestActor $actors, HiringOfferWorkflow $workflow): JsonResponse
    {
        $data = $request->validated();

        return ApiResponse::updated(new HiringRequestItemResource($workflow->respondOnBehalf($request->user(), $actors->resolve($request->user()), $item, HiringOfferStatusEnum::from($data['decision']), $data['reason'] ?? null)), __('hiring.offer_response_saved'));
    }

    public function proposeInterview(Request $request, int $item, AdminHiringRequestActor $actors, HiringInterviewWorkflow $workflow): JsonResponse
    {
        $data = $request->validate(['starts_at' => ['required', 'date', 'after:now']]);

        return ApiResponse::updated(new HiringInterviewResource($workflow->propose($actors->resolve($request->user()), $request->user(), $item, $data['starts_at'])), __('hiring.interview_proposed'));
    }

    public function respondToInterviewOnBehalf(
        RespondToHiringInterviewOnBehalfRequest $request,
        int $item,
        AdminHiringRequestActor $actors,
        HiringInterviewWorkflow $workflow,
    ): JsonResponse {
        $data = $request->validated();

        return ApiResponse::updated(
            new HiringInterviewResource($workflow->respondOnBehalf(
                $actors->resolve($request->user()),
                $request->user(),
                $item,
                $data['party'],
                HiringInterviewResponseEnum::from($data['response']),
                $data['reason'] ?? null,
            )),
            __('hiring.interview_response_saved'),
        );
    }

    public function confirmInterview(Request $request, int $item, AdminHiringRequestActor $actors, HiringInterviewWorkflow $workflow): JsonResponse
    {
        $data = $request->validate(['meeting_url' => ['nullable', 'url:http,https', 'max:2048']]);

        return ApiResponse::updated(new HiringInterviewResource($workflow->confirm($actors->resolve($request->user()), $request->user(), $item, $data['meeting_url'] ?? null)), __('hiring.interview_confirmed'));
    }

    public function startInterview(Request $request, int $item, AdminHiringRequestActor $actors, HiringInterviewWorkflow $workflow): JsonResponse
    {
        return ApiResponse::updated(new HiringInterviewResource($workflow->start($actors->resolve($request->user()), $request->user(), $item)), __('hiring.interview_started'));
    }

    public function completeInterview(Request $request, int $item, AdminHiringRequestActor $actors, HiringInterviewWorkflow $workflow): JsonResponse
    {
        return ApiResponse::updated(new HiringInterviewResource($workflow->complete($actors->resolve($request->user()), $request->user(), $item)), __('hiring.interview_completed'));
    }

    /**
     * Record a Party Decision on Behalf
     *
     * @bodyParam party string Party whose decision is being recorded. Allowed values: client, talent. Defaults to client for backward compatibility. Example: talent
     * @bodyParam decision string required Allowed values: proceed, reject. Example: proceed
     * @bodyParam reason string Optional decision reason. Example: Confirmed after speaking with the talent.
     */
    public function decisionOnBehalf(Request $request, int $item, AdminHiringRequestActor $actors, HiringDecisionWorkflow $workflow): JsonResponse
    {
        $data = $request->validate([
            'party' => ['sometimes', Rule::in(['client', 'talent'])],
            'decision' => ['required', Rule::enum(HiringDecisionEnum::class)],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        return ApiResponse::updated(new HiringRequestItemResource($workflow->submitOnBehalf(
            $request->user(),
            $actors->resolve($request->user()),
            $item,
            $data['party'] ?? 'client',
            HiringDecisionEnum::from($data['decision']),
            $data['reason'] ?? null,
        )), __('hiring.decision_saved'));
    }

    /**
     * Withdraw a Party Decision on Behalf
     *
     * @bodyParam party string Party whose decision is being withdrawn. Allowed values: client, talent. Defaults to client for backward compatibility. Example: talent
     */
    public function withdrawDecisionOnBehalf(Request $request, int $item, AdminHiringRequestActor $actors, HiringDecisionWorkflow $workflow): JsonResponse
    {
        $data = $request->validate(['party' => ['sometimes', Rule::in(['client', 'talent'])]]);

        return ApiResponse::updated(new HiringRequestItemResource($workflow->withdrawOnBehalf(
            $request->user(),
            $actors->resolve($request->user()),
            $item,
            $data['party'] ?? 'client',
        )), __('hiring.decision_withdrawn'));
    }

    public function hold(Request $request, int $item, AdminHiringRequestActor $actors, HiringItemControlWorkflow $workflow): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        return ApiResponse::updated(new HiringRequestItemResource($workflow->holdForAdmin($request->user(), $actors->resolve($request->user()), $item, $data['reason'] ?? null)), __('hiring.item_held'));
    }

    public function resume(Request $request, int $item, AdminHiringRequestActor $actors, HiringItemControlWorkflow $workflow): JsonResponse
    {
        return ApiResponse::updated(new HiringRequestItemResource($workflow->resumeForAdmin($request->user(), $actors->resolve($request->user()), $item)), __('hiring.item_resumed'));
    }

    public function cancel(Request $request, int $item, AdminHiringRequestActor $actors, HiringItemControlWorkflow $workflow): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        return ApiResponse::updated(new HiringRequestItemResource($workflow->cancelForAdmin($request->user(), $actors->resolve($request->user()), $item, $data['reason'] ?? null)), __('hiring.item_cancelled'));
    }
}
