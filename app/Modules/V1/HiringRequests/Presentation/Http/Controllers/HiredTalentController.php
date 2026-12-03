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

    public function show(Request $request, Workspace $workspace, int $item, HiredTalentService $service): JsonResponse
    {
        return ApiResponse::success(new HiredTalentResource(
            $service->show($request->user(), $workspace, $item),
        ));
    }
}
