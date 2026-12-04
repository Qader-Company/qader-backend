<?php

namespace App\Modules\V1\Search\Presentation\Http\Controllers;

use App\Facades\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\V1\Search\Application\Services\TalentPortalSearchService;
use App\Modules\V1\Search\Presentation\Http\Requests\PortalGlobalSearchRequest;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Response;

/**
 * @group Talent
 *
 * @subgroup Search
 */
class TalentPortalSearchController extends Controller
{
    #[Response('{"success":true,"data":{"query":"Qader","requests":[{"type":"hiring_request_item","id":9,"hiring_request_id":20,"reference":"RI-2026-YQV3VMRE","title":"Backend Developer","subtitle":"Qader Technology","status":"offer","created_at":"2026-12-04T09:00:00+02:00"}],"talents":[],"companies":[{"type":"workspace","id":4,"name":"Qader Technology"}]}}', 200, 'Talent-owned search results')]
    public function __invoke(
        PortalGlobalSearchRequest $request,
        TalentPortalSearchService $service,
    ): JsonResponse {
        return ApiResponse::success($service->search(
            $request->user(),
            $request->validated('q'),
            (int) ($request->validated('limit') ?? 5),
        ));
    }
}
