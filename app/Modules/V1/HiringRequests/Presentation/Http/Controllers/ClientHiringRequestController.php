<?php

namespace App\Modules\V1\HiringRequests\Presentation\Http\Controllers;

use App\Facades\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\V1\HiringRequests\Application\Services\ClientHiringRequestService;
use App\Modules\V1\HiringRequests\Presentation\Http\Requests\ListClientHiringRequestsRequest;
use App\Modules\V1\HiringRequests\Presentation\Http\Requests\SendReplacementOfferRequest;
use App\Modules\V1\HiringRequests\Presentation\Http\Requests\SubmitHiringRequestRequest;
use App\Modules\V1\HiringRequests\Presentation\Http\Resources\HiringRequestItemResource;
use App\Modules\V1\HiringRequests\Presentation\Http\Resources\HiringRequestResource;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Client
 *
 * @subgroup Hiring Requests
 */
class ClientHiringRequestController extends Controller
{
    public function index(ListClientHiringRequestsRequest $request, Workspace $workspace, ClientHiringRequestService $service): JsonResponse
    {
        $paginator = $service->paginate($request->user(), $workspace, $request->validated());

        return ApiResponse::success([
            'requests' => HiringRequestResource::collection($paginator->getCollection()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Submit a Hiring Request
     *
     * @response 201 {"success":true,"message":"Hiring request submitted successfully.","data":{"id":30,"reference":"HR-2026-QQBCMT8J","status":"pending","items_count":1,"progress":0,"items":[{"id":12,"status":"pending","talent":{"id":22,"talent_code":"QDR-AB12CD34"}}]}}
     * @response 422 scenario="Talent already has an active request" {"success":false,"message":"The given data was invalid.","errors":{"items":["One or more talents already have an active hiring request in this workspace."]}}
     * @response 422 scenario="Salary outside talent range" {"success":false,"message":"The given data was invalid.","errors":{"items.0.salary_amount":["The offered salary must be within the talent expected salary range."]}}
     * @response 403 scenario="Missing manage permission" {"success":false,"message":"You do not have permission to perform this action."}
     * @response 404 scenario="Workspace not found" {"success":false,"message":"The requested resource was not found."}
     */
    public function store(SubmitHiringRequestRequest $request, Workspace $workspace, ClientHiringRequestService $service): JsonResponse
    {
        return ApiResponse::created(
            new HiringRequestResource($service->submitDirect($request->user(), $workspace, $request->validated())),
            __('hiring.submitted'),
        );
    }

    public function show(Request $request, Workspace $workspace, int $hiringRequest, ClientHiringRequestService $service): JsonResponse
    {
        return ApiResponse::success(new HiringRequestResource($service->show($request->user(), $workspace, $hiringRequest)));
    }

    /**
     * Send a Replacement Offer
     *
     * Creates a new item inside the same active hiring request. Contract work terms are resolved by
     * the backend; the client sends only salary and contract choices, or requests the previous offer.
     *
     * @response 422 scenario="Salary outside replacement range" {"success":false,"message":"The given data was invalid.","errors":{"salary_amount":["The offered salary must be within the talent expected salary range."]}}
     * @response 403 scenario="Missing hiring permission" {"success":false,"message":"You do not have permission to perform this action."}
     * @response 404 scenario="Item or replacement not found" {"success":false,"message":"The requested resource was not found."}
     */
    public function sendReplacementOffer(
        SendReplacementOfferRequest $request,
        Workspace $workspace,
        int $item,
        ClientHiringRequestService $service,
    ): JsonResponse {
        return ApiResponse::created(
            new HiringRequestItemResource($service->sendReplacementOffer(
                $request->user(),
                $workspace,
                $item,
                $request->validated(),
            )),
            __('hiring.replacement_offer_sent'),
        );
    }
}
