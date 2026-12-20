<?php

namespace App\Modules\V1\TalentMarketplace\Presentation\Http\Controllers;

use App\Facades\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\V1\TalentMarketplace\Application\Services\TalentMarketplaceService;
use App\Modules\V1\TalentMarketplace\Presentation\Http\Requests\DisplayMarketplaceCurrencyRequest;
use App\Modules\V1\TalentMarketplace\Presentation\Http\Requests\ListTalentMarketplaceRequest;
use App\Modules\V1\TalentMarketplace\Presentation\Http\Resources\TalentExpertOpinionResource;
use App\Modules\V1\TalentMarketplace\Presentation\Http\Resources\TalentMarketplaceCardResource;
use App\Modules\V1\TalentMarketplace\Presentation\Http\Resources\TalentMarketplaceDetailsResource;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TalentMarketplaceController extends Controller
{
    /**
     * List Talent Marketplace
     *
     * Lists eligible talents. Salaries are displayed in USD by default. Send `display_currency_id` to select another active display currency without changing the original salary.
     *
     * @response scenario="Display currency requested" {
     *   "success": true,
     *   "data": {
     *     "data": [{
     *       "id": 15,
     *       "talent_code": "QDR-AB12CD34",
     *       "indicative_salary": {
     *         "minimum": 3000,
     *         "maximum": 4500,
     *         "currency": {"id": 1, "code": "USD", "symbol": "$", "name": "US Dollar"},
     *         "display": {
     *           "minimum": 11250,
     *           "maximum": 16875,
     *           "currency": {"id": 2, "code": "SAR", "symbol": "﷼", "name": "Saudi Riyal"},
     *           "rate_effective_at": "2026-12-10T00:00:00Z"
     *         },
     *         "conversion_unavailable": false
     *       }
     *     }],
     *     "links": {},
     *     "meta": {"selected_talents_count": 1}
     *   }
     * }
     */
    public function index(
        ListTalentMarketplaceRequest $request,
        Workspace $workspace,
        TalentMarketplaceService $service,
    ) {
        $result = $service->list($request->user(), $workspace, $request->validated());
        $payload = TalentMarketplaceCardResource::collection($result['paginator'])
            ->response()
            ->getData(true);
        $payload['meta']['selected_talents_count'] = $result['selected_talents_count'];

        return ApiResponse::success($payload);
    }

    public function filters(Request $request, Workspace $workspace, TalentMarketplaceService $service)
    {
        return ApiResponse::success($service->filters($request->user(), $workspace));
    }

    /**
     * Get Talent Marketplace Profile
     *
     * `display_currency_id` is presentation-only and defaults to USD. The original indicative salary is never replaced.
     * When rates are unavailable, `display` is null and `conversion_unavailable` is true.
     */
    public function show(
        DisplayMarketplaceCurrencyRequest $request,
        Workspace $workspace,
        Talent $talent,
        TalentMarketplaceService $service,
    ) {
        return ApiResponse::success(new TalentMarketplaceDetailsResource(
            $service->details(
                $request->user(),
                $workspace,
                $talent,
                $request->filled('display_currency_id')
                    ? $request->integer('display_currency_id')
                    : null,
            ),
        ));
    }

    /**
     * List Suggested Talent Replacements
     *
     * Accepts the optional `display_currency_id` query parameter and applies it to every suggested talent card.
     *
     * @response 200 scenario="Suggestions available" {"success":true,"data":{"suggested_replacements":[{"id":22,"talent_code":"QDR-AB12CD34","job_title":{"id":10,"name":"Backend Developer"},"notice_period_days":30,"indicative_salary":{"minimum":5000,"maximum":7000,"currency":{"id":1,"code":"USD","symbol":"$","name":"US Dollar"}},"is_selected":false,"available_actions":["view_profile","add_to_squad"]}]}}
     * @response 403 scenario="Missing marketplace permission" {"success":false,"message":"You do not have permission to perform this action."}
     * @response 404 scenario="Hiring item not found" {"success":false,"message":"The requested resource was not found."}
     * @response 409 scenario="Item is not rejected" {"success":false,"message":"Suggested replacements are only available for a rejected hiring item."}
     */
    public function suggestedReplacements(
        DisplayMarketplaceCurrencyRequest $request,
        Workspace $workspace,
        int $item,
        TalentMarketplaceService $service,
    ): JsonResponse {
        return ApiResponse::success([
            'suggested_replacements' => TalentMarketplaceCardResource::collection(
                $service->suggestedReplacements(
                    $request->user(),
                    $workspace,
                    $item,
                    $request->filled('display_currency_id')
                        ? $request->integer('display_currency_id')
                        : null,
                ),
            ),
        ]);
    }

    /**
     * @response scenario="Expert opinion available" {
     *   "success": true,
     *   "data": {
     *     "talent_code": "QDR-9102",
     *     "ratings": {
     *       "technical_skills": 4,
     *       "communication_skills": 5,
     *       "problem_solving": 4,
     *       "soft_skills": 5
     *     },
     *     "average_rating": 4.5,
     *     "recommended_salary": {
     *       "min": "6500.0000",
     *       "max": "8500.0000",
     *       "currency": {
     *         "id": 1,
     *         "code": "USD",
     *         "symbol": "$",
     *         "name": "US Dollar"
     *       }
     *     },
     *     "reports": {
     *       "hr": "Demonstrates strong leadership and collaboration.",
     *       "technical": "Exhibits advanced technical proficiency and delivers high-quality solutions.",
     *       "psychology": "Displays adaptability and composure under pressure."
     *     },
     *     "final_feedback": "Recommended for hiring.",
     *     "tips": [
     *       {
     *         "title": "Highlight measurable impact",
     *         "priority": "high",
     *         "description": "Add measurable outcomes to recent projects.",
     *         "display_order": 1
     *       },
     *       {
     *         "title": "Expand project details",
     *         "priority": "medium",
     *         "description": "Explain your role and the technologies used in each project.",
     *         "display_order": 2
     *       }
     *     ]
     *   }
     * }
     * @response 403 scenario="Expert opinion payment required" {"success":false,"message":"Purchase the expert opinion to view this report."}
     * @response 404 scenario="Expert opinion unavailable" {"success":false,"message":"The expert opinion is not available yet."}
     */
    public function expertOpinion(
        Request $request,
        Workspace $workspace,
        Talent $talent,
        TalentMarketplaceService $service,
    ) {
        return ApiResponse::success(new TalentExpertOpinionResource(
            $service->expertOpinion($request->user(), $workspace, $talent),
        ));
    }
}
