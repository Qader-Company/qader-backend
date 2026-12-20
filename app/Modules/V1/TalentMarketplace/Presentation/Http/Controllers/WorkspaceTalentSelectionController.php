<?php

namespace App\Modules\V1\TalentMarketplace\Presentation\Http\Controllers;

use App\Facades\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\V1\ContractTypes\Presentation\Http\Resources\ClientContractTypeResource;
use App\Modules\V1\TalentMarketplace\Application\Services\TalentMarketplaceService;
use App\Modules\V1\TalentMarketplace\Presentation\Http\Requests\ListWorkspaceTalentSelectionsRequest;
use App\Modules\V1\TalentMarketplace\Presentation\Http\Requests\StoreWorkspaceTalentSelectionRequest;
use App\Modules\V1\TalentMarketplace\Presentation\Http\Resources\TalentMarketplaceCardResource;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use Illuminate\Http\Request;

class WorkspaceTalentSelectionController extends Controller
{
    /**
     * List Selected Talents
     *
     * Uses USD by default and accepts the optional `display_currency_id` query parameter. Converted values are added under
     * `selections[].indicative_salary.display` without replacing the original salary.
     */
    public function index(
        ListWorkspaceTalentSelectionsRequest $request,
        Workspace $workspace,
        TalentMarketplaceService $service,
    ) {
        $result = $service->selections(
            $request->user(),
            $workspace,
            $request->integer('per_page', 12),
            $request->filled('display_currency_id')
                ? $request->integer('display_currency_id')
                : null,
        );

        $data = TalentMarketplaceCardResource::collection($result['paginator'])
            ->response()
            ->getData(true);
        $data['selections'] = $data['data'];
        unset($data['data']);
        $data['contract_types'] = ClientContractTypeResource::collection($result['contract_types'])
            ->resolve($request);

        return ApiResponse::success($data);
    }

    /**
     * Add Talent to Squad
     *
     * @response 201 {"success":true,"message":"Talent added to the squad successfully.","data":{"id":22,"talent_code":"QDR-AB12CD34","notice_period_days":30,"is_selected":true,"available_actions":["view_profile","remove_from_squad"]}}
     * @response 422 scenario="Already selected" {"success":false,"message":"The given data was invalid.","errors":{"talent_id":["This talent is already selected."]}}
     * @response 403 scenario="Missing manage permission" {"success":false,"message":"You do not have permission to perform this action."}
     * @response 404 scenario="Talent unavailable" {"success":false,"message":"The requested resource was not found."}
     */
    public function store(
        StoreWorkspaceTalentSelectionRequest $request,
        Workspace $workspace,
        TalentMarketplaceService $service,
    ) {
        return ApiResponse::created(
            new TalentMarketplaceCardResource($service->addSelection(
                $request->user(),
                $workspace,
                $request->integer('talent_id'),
            )),
            __('marketplace.selection_added'),
        );
    }

    public function destroy(
        Request $request,
        Workspace $workspace,
        Talent $talent,
        TalentMarketplaceService $service,
    ) {
        $service->removeSelection($request->user(), $workspace, $talent);

        return ApiResponse::deleted(__('marketplace.selection_removed'));
    }
}
