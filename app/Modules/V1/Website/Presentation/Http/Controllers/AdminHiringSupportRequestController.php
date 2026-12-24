<?php

namespace App\Modules\V1\Website\Presentation\Http\Controllers;

use App\Facades\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\V1\Website\Domain\Models\HiringSupportRequest;
use App\Modules\V1\Website\Presentation\Http\Resources\AdminHiringSupportRequestResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Admin
 *
 * @subgroup Website Hiring Support Requests
 */
class AdminHiringSupportRequestController extends Controller
{
    /**
     * List website hiring support requests.
     *
     * @queryParam per_page integer Number of records per page, between 1 and 100. Example: 20
     * @queryParam page integer Page number. Example: 1
     */
    public function index(Request $request): JsonResponse
    {
        $filters = validator($request->query(), ['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']])->validate();
        $paginator = HiringSupportRequest::query()
            ->with('country.translations')
            ->latest()
            ->latest('id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return ApiResponse::success([
            'requests' => AdminHiringSupportRequestResource::collection($paginator->getCollection()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Get a website hiring support request.
     *
     * @urlParam supportRequest integer required The website hiring support request ID. Example: 1
     */
    public function show(HiringSupportRequest $supportRequest): JsonResponse
    {
        return ApiResponse::success(new AdminHiringSupportRequestResource(
            $supportRequest->load('country.translations'),
        ));
    }
}
