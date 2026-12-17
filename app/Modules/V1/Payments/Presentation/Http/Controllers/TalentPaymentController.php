<?php

namespace App\Modules\V1\Payments\Presentation\Http\Controllers;

use App\Facades\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\V1\Payments\Application\Services\CreatePaymentCheckoutService;
use App\Modules\V1\Payments\Application\Services\ReconcilePendingPaymentsService;
use App\Modules\V1\Payments\Domain\Models\Payment;
use App\Modules\V1\Payments\Presentation\Http\Requests\CreatePaymentCheckoutRequest;
use App\Modules\V1\Payments\Presentation\Http\Resources\PaymentCheckoutResource;
use App\Modules\V1\Payments\Presentation\Http\Resources\PaymentResource;
use App\Modules\V1\TalentApplications\Application\Services\TalentEvaluationAccessService;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\Talents\Domain\Models\Talent;
use Illuminate\Http\Request;

class TalentPaymentController extends Controller
{
    /**
     * @response scenario="Checkout created" {"success":true,"data":{"payment":{"reference":"7b846da6-4cf8-42a3-aebc-e47d97d79261","service":"detailed_rejection_feedback","amount":"100.0000","currency":"EGP","status":"processing","paid_at":null,"created_at":"2026-11-25T12:00:00.000000Z"},"checkout":{"mode":"redirect","checkout_url":"https://gateway.example/checkout/456","client_token":null,"public_config":{},"expires_at":"2026-11-25T12:30:00+00:00"}}}
     * @response 404 scenario="Application has no purchasable report" {"success":false,"message":"This evaluation is not available for purchase."}
     */
    public function checkout(
        CreatePaymentCheckoutRequest $request,
        TalentApplication $application,
        TalentEvaluationAccessService $evaluations,
        CreatePaymentCheckoutService $payments,
    ) {
        $talentId = Talent::query()->where('user_id', $request->user()->id)->value('id');
        abort_unless((int) $application->talent_id === (int) $talentId, 404);
        abort_unless($evaluations->hasReport($application), 404);

        return ApiResponse::success(new PaymentCheckoutResource(
            $payments->forTalent($request->user(), $application),
        ));
    }

    /**
     * Get Payment Status
     *
     * Reading a `pending` or `processing` payment verifies its latest status with the payment gateway.
     *
     * @response scenario="Paid" {"success":true,"data":{"reference":"7b846da6-4cf8-42a3-aebc-e47d97d79261","service":"detailed_rejection_feedback","amount":"100.0000","currency":"EGP","status":"paid","paid_at":"2026-12-17T12:02:00.000000Z","created_at":"2026-12-17T12:00:00.000000Z"}}
     * @response 404 scenario="Payment does not belong to talent" {"success":false,"message":"The requested resource was not found."}
     */
    public function show(
        Request $request,
        Payment $payment,
        ReconcilePendingPaymentsService $reconciliation,
    ) {
        abort_unless((int) $payment->payer_user_id === (int) $request->user()->id, 404);

        return ApiResponse::success(new PaymentResource($reconciliation->reconcilePayment($payment)));
    }
}
