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
     * @response 200 {"success":true,"data":{"id":12,"reference":"RI-2026-YQV3VMRE","talent":{"id":22,"talent_code":"QDR-AB12CD34","full_name":"Demo Talent","email":"talent@qader.test","phone_country_code":"+20","phone_number":"1000000000","linkedin_url":"https://linkedin.com/in/demo-talent"},"contract_type":"managed","salary":{"amount":"6500.0000","currency":{"id":1,"code":"USD","symbol":"$","name":"US Dollar"}},"notice_period_days":30,"start_date":"2027-01-15","available_actions":["view"]}}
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
