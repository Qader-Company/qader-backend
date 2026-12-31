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
    /**
     * List Hiring Requests
     *
     * `totals_by_currency` contains the latest offered salaries grouped without combining different currencies.
     *
     * @responseField data.requests[].totals_by_currency array Latest offer totals grouped by currency.
     * @responseField data.requests[].totals_by_currency[].currency string Three-letter currency code. Example: USD
     * @responseField data.requests[].totals_by_currency[].amount string Total salary amount in that currency. Example: 5462
     */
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
     * @response 201 {"success":true,"message":"Hiring request submitted successfully.","data":{"id":30,"reference":"HR-2026-QQBCMT8J","status":"pending","items_count":1,"progress":0,"items":[{"id":12,"status":"pending","talent":{"id":22,"talent_code":"QDR-AB12CD34","seniority_level":{"value":"senior","label":"Senior"},"years_of_experience":7,"gender":"male","notice_period_days":30,"willing_to_relocate":true,"indicative_salary":{"minimum":5000,"maximum":7000,"currency":{"id":1,"code":"USD","symbol":"$","name":"US Dollar"}}}}]}}
     * @response 422 scenario="Talent belongs to another blocking request" {"success":false,"message":"The given data was invalid.","errors":{"items":["One or more talents are already linked to a pending, active, or completed hiring request."]}}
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

    /**
     * Get a hiring request with its talent profiles.
     *
     * @response 200 {"success":true,"data":{"id":30,"reference":"HR-2026-QQBCMT8J","status":"pending","items_count":1,"progress":0,"items":[{"id":12,"status":"pending","talent":{"id":22,"talent_code":"QDR-AB12CD34","seniority_level":{"value":"senior","label":"Senior"},"years_of_experience":7,"gender":"male","notice_period_days":30,"willing_to_relocate":true,"indicative_salary":{"minimum":5000,"maximum":7000,"currency":{"id":1,"code":"USD","symbol":"$","name":"US Dollar"}}}}]}}
     */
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
     * @response 201 scenario="Replacement offer sent" {"success":true,"message":"Replacement offer sent successfully.","data":{"id":41,"reference":"RI-2026-RPLC1234","status":"offer","status_label":"Offer","contract_type":"managed","interview_required":true,"company":{"id":3,"name":"Qader Demo Company","logo_url":null,"industries":[{"id":1,"name":"Information Technology"}],"location":"Cairo, Egypt","website_url":"https://example.com"},"talent":{"id":25,"talent_code":"QDR-EF56GH78","job_title":{"id":10,"name":"Senior Backend Developer"}},"offer":{"id":52,"proposed_by":"client","salary_amount":"6500.0000","currency":{"id":1,"code":"USD","symbol":"$","name":"US Dollar"},"work_type":"full_time","work_mode":"hybrid","work_start_day":"sunday","work_end_day":"thursday","work_start_time":"09:00:00","work_end_time":"17:00:00","hybrid_work_days":["thursday"],"work_hours":8,"notice_period_days":30,"work_location":"Cairo, Egypt","work_latitude":"30.0444200","work_longitude":"31.2357120","status":"pending","status_label":"Pending","sent_at":"2026-12-17T12:00:00.000000Z","response_due_at":"2026-12-19T12:00:00.000000Z","responded_at":null,"start_date":null,"is_overdue":false,"closure_reason":null,"offered_by":null,"created_at":"2026-12-17T12:00:00.000000Z"},"interview":null,"interview_status":null,"interview_status_label":null,"client_decision":null,"client_decision_reason":null,"client_decided_at":null,"decision_due_at":null,"available_actions":["view","hold","cancel"],"rejection_reason":null,"rejected_by":null,"rejected_at":null,"hold_reason":null,"held_by":null,"held_at":null,"cancellation_reason":null,"cancelled_by":null,"cancelled_at":null,"updated_at":"2026-12-17T12:00:00.000000Z"}}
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
