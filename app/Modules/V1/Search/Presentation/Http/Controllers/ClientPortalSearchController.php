<?php

namespace App\Modules\V1\Search\Presentation\Http\Controllers;

use App\Facades\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\V1\Search\Application\Services\ClientPortalSearchService;
use App\Modules\V1\Search\Presentation\Http\Requests\PortalGlobalSearchRequest;
use App\Modules\V1\TalentMarketplace\Presentation\Http\Resources\TalentMarketplaceCardResource;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Knuckles\Scribe\Attributes\Response;

/**
 * @group Client
 *
 * @subgroup Search
 */
class ClientPortalSearchController extends Controller
{
    #[Response('{"success":true,"data":{"query":"Backend","requests":[{"type":"hiring_request","id":20,"reference":"HR-2026-MYY6WXEB","title":"HR-2026-MYY6WXEB","subtitle":"Qader Technology","status":"active","created_at":"2026-12-04T09:00:00+02:00"}],"talents":[{"id":22,"talent_code":"QDR-2847","image":"https://api.example.com/storage/images/default-talent-avatar.svg","job_title":{"id":4,"name":"Backend Developer"},"professional_field":null,"seniority_level":{"value":"senior","label":"Senior"},"years_of_experience":8,"location":{"country":null,"city":null},"work_types":[],"work_modes":[],"indicative_salary":{"minimum":4500,"maximum":6000,"currency":null},"top_skills":[],"is_selected":false,"available_actions":["view_profile"]}],"companies":[]}}', 200, 'Workspace-scoped client search results')]
    public function __invoke(
        PortalGlobalSearchRequest $request,
        Workspace $workspace,
        ClientPortalSearchService $service,
    ): JsonResponse {
        $result = $service->search(
            $request->user(),
            $workspace,
            $request->validated('q'),
            (int) ($request->validated('limit') ?? 5),
        );
        $result['talents'] = TalentMarketplaceCardResource::collection($result['talents'])->resolve($request);

        return ApiResponse::success($result);
    }
}
