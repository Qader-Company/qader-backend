<?php

namespace App\Modules\V1\Workspaces\Presentation\Http\Controllers;

use App\Facades\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\V1\Workspaces\Application\Services\WorkspaceService;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use App\Modules\V1\Workspaces\Presentation\Http\Requests\StoreWorkspaceRequest;
use App\Modules\V1\Workspaces\Presentation\Http\Requests\UpdateWorkspaceRequest;
use App\Modules\V1\Workspaces\Presentation\Http\Resources\WorkspaceResource;
use Illuminate\Http\Request;

class WorkspaceController extends Controller
{
    public function index(Request $r, WorkspaceService $s)
    {
        return ApiResponse::success(WorkspaceResource::collection($s->list($r->user())));
    }

    public function store(StoreWorkspaceRequest $r, WorkspaceService $s)
    {
        return ApiResponse::created(new WorkspaceResource($s->create($r->user(), $r->validated())));
    }

    public function show(Request $r, Workspace $workspace, WorkspaceService $s)
    {
        return ApiResponse::success(new WorkspaceResource($s->show($r->user(), $workspace)));
    }

    public function update(UpdateWorkspaceRequest $r, Workspace $workspace, WorkspaceService $s)
    {
        return ApiResponse::updated(new WorkspaceResource($s->update($r->user(), $workspace, $r->validated())));
    }

    /** View the workspace tax card inline, or download it with ?download=1. */
    public function taxCard(Request $r, Workspace $workspace, WorkspaceService $s)
    {
        $media = $s->taxCard($r->user(), $workspace);

        return $r->boolean('download')
            ? response()->download($media->getPath(), $media->file_name)
            : response()->file($media->getPath(), ['Content-Type' => $media->mime_type]);
    }

    /**
     * Workspace Dashboard
     *
     * `active_hiring_requests` counts pending and active requests. `team` contains accepted talents from completed requests.
     * Projects remain empty until the work-management module is introduced.
     *
     * @response 200 {"success":true,"data":{"workspace_id":3,"team_members":1,"active_hiring_requests":2,"active_contracts":1,"active_projects":0,"recent_hiring_requests":[{"id":52,"reference":"HR-QA-HIRED","status":"completed","status_label":"Completed","items_count":1,"progress":100,"created_at":"2026-12-20T10:00:00.000000Z","positions":[{"item_id":29,"job_title":{"id":1,"name":"Backend Developer"},"professional_field":{"id":1,"slug":"software-development","name":"Software Development"},"work_mode":"hybrid"}]}],"team":[{"id":29,"reference":"RI-QA-HIRED","talent":{"id":1,"talent_code":"QDR-AB12CD34","full_name":"Demo Talent","email":"talent@qader.test","phone_country_code":"+20","phone_number":"1000000000","phone":"+20 1000000000","linkedin_url":"https://www.linkedin.com/in/qa-client-flow","years_of_experience":7,"seniority_level":"senior","location":"Cairo, Egypt"},"job_title":{"id":1,"name":"Backend Developer"},"contract_type":"managed","notice_period_days":30,"start_date":"2027-01-19","available_actions":["view"]}],"projects":[]}}
     */
    public function dashboard(Request $r, Workspace $workspace, WorkspaceService $s)
    {
        return ApiResponse::success($s->dashboard($r->user(), $workspace));
    }
}
