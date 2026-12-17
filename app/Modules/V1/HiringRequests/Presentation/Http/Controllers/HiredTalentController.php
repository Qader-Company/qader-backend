<?php

namespace App\Modules\V1\HiringRequests\Presentation\Http\Controllers;

use App\Facades\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\V1\HiringRequests\Application\Services\HiredTalentService;
use App\Modules\V1\HiringRequests\Presentation\Http\Requests\ListHiredTalentsRequest;
use App\Modules\V1\HiringRequests\Presentation\Http\Resources\HiredTalentResource;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Client
 *
 * @subgroup Hired Talents
 */
class HiredTalentController extends Controller
{
    /**
     * List Hired Talents
     *
     * @response 200 {"success":true,"data":{"talents":[{"id":12,"reference":"RI-2026-YQV3VMRE","talent":{"id":22,"talent_code":"QDR-AB12CD34","full_name":"Demo Talent","email":"talent@qader.test","phone_country_code":"+20","phone_number":"1000000000","phone":"+20 1000000000","linkedin_url":"https://linkedin.com/in/demo-talent","years_of_experience":7,"seniority_level":"senior","location":"Cairo, Egypt"},"job_title":{"id":10,"name":"Senior Backend Developer"},"contract_type":"managed","salary":{"amount":"6500.0000","currency":{"id":1,"code":"USD","symbol":"$","name":"US Dollar"}},"work":{"type":"full_time","mode":"hybrid","start_day":"sunday","end_day":"thursday","start_time":"09:00:00","end_time":"17:00:00","hours":8,"hybrid_work_days":["thursday"],"location":"Cairo, Egypt","latitude":"30.0444200","longitude":"31.2357120"},"notice_period_days":30,"contracted_at":"2026-12-17T10:00:00.000000Z","start_date":"2027-01-16","hiring_request":{"id":30,"reference":"HR-2026-QQBCMT8J"},"workspace":{"id":3,"name":"Qader Demo Company"},"available_actions":["view"]}],"meta":{"current_page":1,"last_page":1,"per_page":15,"total":1}}}
     * @response 403 scenario="Missing hiring view permission" {"success":false,"message":"You do not have permission to perform this action."}
     * @response 404 scenario="Workspace not found" {"success":false,"message":"The requested resource was not found."}
     */
    public function index(ListHiredTalentsRequest $request, Workspace $workspace, HiredTalentService $service): JsonResponse
    {
        $paginator = $service->paginate($request->user(), $workspace, $request->validated());

        return ApiResponse::success([
            'talents' => HiredTalentResource::collection($paginator->getCollection()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Get a Hired Talent
     *
     * Contact and contract data are returned only after the item is accepted and its parent request is completed.
     *
     * @response 200 {"success":true,"data":{"id":12,"reference":"RI-2026-YQV3VMRE","talent":{"id":22,"talent_code":"QDR-AB12CD34","full_name":"Demo Talent","email":"talent@qader.test","phone_country_code":"+20","phone_number":"1000000000","phone":"+20 1000000000","linkedin_url":"https://linkedin.com/in/demo-talent","years_of_experience":7,"seniority_level":"senior","location":"Cairo, Egypt"},"job_title":{"id":10,"name":"Senior Backend Developer"},"contract_type":"managed","salary":{"amount":"6500.0000","currency":{"id":1,"code":"USD","symbol":"$","name":"US Dollar"}},"work":{"type":"full_time","mode":"hybrid","start_day":"sunday","end_day":"thursday","start_time":"09:00:00","end_time":"17:00:00","hours":8,"hybrid_work_days":["thursday"],"location":"Cairo, Egypt","latitude":"30.0444200","longitude":"31.2357120"},"notice_period_days":30,"contracted_at":"2026-12-17T10:00:00.000000Z","start_date":"2027-01-16","hiring_request":{"id":30,"reference":"HR-2026-QQBCMT8J"},"workspace":{"id":3,"name":"Qader Demo Company"},"available_actions":["view"]}}
     * @response 403 scenario="Missing hiring view permission" {"success":false,"message":"You do not have permission to perform this action."}
     * @response 404 scenario="Item is not a completed hire" {"success":false,"message":"The requested resource was not found."}
     */
    public function show(Request $request, Workspace $workspace, int $item, HiredTalentService $service): JsonResponse
    {
        return ApiResponse::success(new HiredTalentResource(
            $service->show($request->user(), $workspace, $item),
        ));
    }
}
