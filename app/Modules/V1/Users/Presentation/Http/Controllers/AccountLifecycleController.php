<?php

namespace App\Modules\V1\Users\Presentation\Http\Controllers;

use App\Facades\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\V1\Authentication\Presentation\Http\Requests\EmailValidationRequest;
use App\Modules\V1\Users\Application\Services\AccountLifecycleService;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use App\Modules\V1\Users\Presentation\Http\Requests\DeleteAccountRequest;
use App\Modules\V1\Users\Presentation\Http\Requests\RestoreAccountRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccountLifecycleController extends Controller
{
    /**
     * @response scenario="Eligible account" {"success":true,"data":{"can_delete":true,"retention_days":30,"blockers":[]}}
     * @response scenario="Talent blocked by completed hiring" {"success":true,"data":{"can_delete":false,"retention_days":30,"blockers":["Your account cannot be deleted because it is linked to a completed hiring request with an accepted offer."]}}
     * @response scenario="Client blocked by workspaces" {"success":true,"data":{"can_delete":false,"retention_days":30,"blockers":["Delete or permanently remove your workspaces before deleting your account.","Leave all workspaces before deleting your account."]}}
     */
    public function eligibility(Request $request, AccountLifecycleService $service): JsonResponse
    {
        return ApiResponse::success($service->eligibility($request->user()));
    }

    /**
     * @response {"success":true,"message":"Your account has been scheduled for deletion.","data":{"deleted_at":"2026-12-15T10:00:00+00:00","restore_until":"2027-01-14T10:00:00+00:00","retention_days":30}}
     * @response 409 scenario="Account has dependencies" {"success":false,"message":"Your account cannot be deleted while it belongs to a workspace."}
     * @response 422 scenario="Deletion not confirmed" {"success":false,"message":"The confirmation field must be accepted.","errors":{"confirmation":["The confirmation field must be accepted."]}}
     */
    public function destroy(DeleteAccountRequest $request, AccountLifecycleService $service): JsonResponse
    {
        return ApiResponse::success(
            $service->delete($request->user()),
            __('auth.account_scheduled_for_deletion'),
        );
    }

    /**
     * @urlParam type string required Account portal. Allowed values: talent, client. Example: talent
     *
     * @bodyParam email string required Email of the deleted account. Example: user@example.com
     *
     * @response {"success":true,"message":"Verification code sent successfully."}
     */
    public function sendRestorationOtp(
        EmailValidationRequest $request,
        string $type,
        AccountLifecycleService $service,
    ): JsonResponse {
        $service->sendRestorationOtp($request->validated('email'), $this->portal($type));

        return ApiResponse::message(__('auth.code_sent'));
    }

    /**
     * @urlParam type string required Account portal. Allowed values: talent, client. Example: talent
     *
     * @response {"success":true,"message":"Your account has been restored. You can now sign in.","data":{"restored":true}}
     * @response 409 scenario="Restoration period expired" {"success":false,"message":"The account restoration period has expired."}
     * @response 422 scenario="Invalid OTP" {"success":false,"message":"The given data was invalid.","errors":{"otp":["The account restoration code is invalid or has expired."]}}
     */
    public function restore(
        RestoreAccountRequest $request,
        string $type,
        AccountLifecycleService $service,
    ): JsonResponse {
        $service->restore(
            $request->validated('email'),
            $request->validated('otp'),
            $this->portal($type),
        );

        return ApiResponse::success(['restored' => true], __('auth.account_restored'));
    }

    private function portal(string $type): PortalTypeEnum
    {
        $portal = PortalTypeEnum::tryFrom($type);
        abort_unless(in_array($portal, [PortalTypeEnum::TALENT, PortalTypeEnum::CLIENT], true), 404);

        return $portal;
    }
}
