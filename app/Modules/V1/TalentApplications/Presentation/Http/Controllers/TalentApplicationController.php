<?php

namespace App\Modules\V1\TalentApplications\Presentation\Http\Controllers;

use App\Facades\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\V1\HiringRequests\Application\Services\TalentHiringProcessSummary;
use App\Modules\V1\Payments\Domain\ValueObjects\PaidServiceEnum;
use App\Modules\V1\TalentApplications\Application\Services\InterviewStateSynchronizer;
use App\Modules\V1\TalentApplications\Application\Services\TalentApplicationQuizService;
use App\Modules\V1\TalentApplications\Application\Services\TalentEvaluationAccessService;
use App\Modules\V1\TalentApplications\Application\Services\TalentInterviewWorkflow;
use App\Modules\V1\TalentApplications\Application\Services\TalentReviewFaqService;
use App\Modules\V1\TalentApplications\Application\UseCases\GetTalentApplicationUseCase;
use App\Modules\V1\TalentApplications\Presentation\Http\Requests\RejectInterviewSlotsRequest;
use App\Modules\V1\TalentApplications\Presentation\Http\Resources\TalentApplicationResource;
use App\Modules\V1\TalentApplications\Presentation\Http\Resources\TalentInterviewResource;
use App\Modules\V1\TalentApplications\Presentation\Http\Resources\TalentReviewFaqResource;
use App\Modules\V1\Talents\Application\UseCases\GetTalentProfileUseCase;
use App\Settings\PaidServicesSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TalentApplicationController extends Controller
{
    /**
     * @response 404 scenario="Application not submitted" {"success":false,"message":"No application has been submitted yet."}
     * @response scenario="Application status" {"success":true,"data":{"id":1,"status":"under_review","status_label":"Under Review","application_status":"under_review","effective_status":"under_review","screen_state":"under_review","status_message":{"key":"under_review","type":"info","title":"Your Profile Is Being Reviewed","message":"A Qader reviewer has opened your application and is evaluating your profile. During this phase, you can’t update your profile information."},"submitted_at":"2026-10-19T08:45:00.000000Z","review_decided_at":null,"reapply_at":null,"can_reapply":false,"is_blacklisted":false,"profile_completion_at_submission":100,"snapshot_version":1,"snapshot_captured_at":"2026-10-19T08:45:00.000000Z","submitted_cv":{"id":10,"file_name":"ahmed-cv.pdf","download_url":"http://localhost:8000/api/v1/talent/profile/media/10/download"},"evaluation_is_available":false,"interview":null,"current_interview":null,"interview_history":[],"faqs":[]}}
     *
     * @response 200 scenario="Quiz required" {"success":true,"data":{"id":1,"status":"under_review","status_label":"Under Review","application_status":"under_review","effective_status":"under_review","screen_state":"quiz_required","status_message":{"key":"quiz_required","type":"info","title":"Quiz required","message":"Complete the quiz to see the next step of your application."},"submitted_at":"2026-10-19T08:45:00.000000Z","review_decided_at":null,"reapply_at":null,"can_reapply":false,"is_blacklisted":false,"profile_completion_at_submission":100,"snapshot_version":1,"snapshot_captured_at":"2026-10-19T08:45:00.000000Z","submitted_cv":{"id":10,"file_name":"ahmed-cv.pdf","download_url":"http://localhost:8000/api/v1/talent/profile/media/10/download"},"evaluation_is_available":false,"interview":null,"current_interview":null,"interview_history":[],"faqs":[],"interview_required":true,"quiz_required":true,"quiz":{"status":"not_started","questions_count":12,"duration_minutes":30,"remaining_seconds":null,"started_at":null,"expires_at":null,"submitted_at":null}}}
     * @response 200 scenario="Quiz submitted, profile review ongoing" {"success":true,"data":{"id":1,"status":"under_review","status_label":"Under Review","application_status":"under_review","effective_status":"under_review","screen_state":"under_review","status_message":{"key":"under_review","type":"info","title":"Your Profile Is Being Reviewed","message":"A Qader reviewer has opened your application and is evaluating your profile. During this phase, you can’t update your profile information."},"submitted_at":"2026-10-19T08:45:00.000000Z","review_decided_at":null,"reapply_at":null,"can_reapply":false,"is_blacklisted":false,"profile_completion_at_submission":100,"snapshot_version":1,"snapshot_captured_at":"2026-10-19T08:45:00.000000Z","submitted_cv":{"id":10,"file_name":"ahmed-cv.pdf","download_url":"http://localhost:8000/api/v1/talent/profile/media/10/download"},"evaluation_is_available":false,"interview":null,"current_interview":null,"interview_history":[],"faqs":[],"interview_required":true,"quiz_required":true,"quiz":{"status":"submitted","questions_count":12,"duration_minutes":30,"remaining_seconds":0,"started_at":"2026-12-31T10:00:00.000000Z","expires_at":"2026-12-31T10:30:00.000000Z","submitted_at":"2026-12-31T10:10:00.000000Z"}}}
     *
     * @responseField interview_required boolean Whether the application includes an interview stage.
     * @responseField quiz_required boolean Whether the application includes a quiz.
     * @responseField quiz object|null Quiz summary. Status is not_started, in_progress, submitted or expired.
     * @responseField quiz.questions_count integer Number of questions in the quiz.
     * @responseField quiz.duration_minutes integer Quiz time limit in minutes.
     * @responseField quiz.remaining_seconds integer|null Countdown calculated by the server. Null before starting and zero after closing.
     * @responseField status_message object Localized message for the current application screen state.
     * @responseField status_message.key string Stable key matching screen_state.
     * @responseField status_message.type string UI semantic type: info, success, warning, or error.
     * @responseField status_message.title string Localized message title.
     * @responseField status_message.message string Localized message body.
     * @responseField evaluation_purchase object|null Purchase metadata for the available evaluation report; null until a report exists.
     * @responseField evaluation_purchase.service string Paid service identifier.
     * @responseField evaluation_purchase.price object Current admin-configured amount and currency, available before checkout.
     * @responseField evaluation_purchase.is_purchased boolean Whether the authenticated talent has already purchased access.
     * @responseField evaluation_purchase.payment_required boolean Whether payment is required for this service.
     * @responseField evaluation_purchase.includes_cv_review boolean Whether the paid report includes the CV review shown in the design.
     * @responseField evaluation_purchase.skips_reapply_waiting_period boolean Whether this service is configured to bypass the reapplication waiting period.
     * @responseField active_hiring_processes.value integer Total active hiring processes currently visible to the talent.
     * @responseField active_hiring_processes.current_period_count integer Active hiring processes created during the current calendar month.
     * @responseField active_hiring_processes.previous_period_count integer Active hiring processes created during the previous calendar month.
     * @responseField active_hiring_processes.trend_percentage float|null Percentage change from the previous month; null when the previous value is zero and the current value is positive.
     * @responseField active_hiring_processes.period string Comparison period. Example: month
     */
    public function show(
        Request $request,
        GetTalentProfileUseCase $profiles,
        GetTalentApplicationUseCase $applications,
        TalentReviewFaqService $faqs,
        InterviewStateSynchronizer $synchronizer,
        TalentEvaluationAccessService $evaluationAccess,
        PaidServicesSettings $paidServices,
        TalentHiringProcessSummary $hiringProcesses,
        TalentApplicationQuizService $quiz,
    ): JsonResponse {
        $profile = $profiles->execute($request->user()->id);
        $application = $applications->execute($profile->id);
        $quizSummary = $quiz->summary($application);
        $application->load([
            'media', 'blacklistEntry', 'interviews.slots',
        ]);
        foreach ($application->interviews as $interview) {
            $synchronizer->synchronize($interview);
        }
        $application->load([
            'interview.slots', 'interviews.slots',
        ]);
        $resource = new TalentApplicationResource($application);
        $data = $resource->resolve($request);
        $data['quiz'] = $quizSummary;
        $evaluationStatus = $evaluationAccess->status($profile);
        $evaluationApplication = $evaluationAccess->evaluationApplication($profile);
        $evaluationService = $evaluationApplication === null
            ? null
            : $evaluationAccess->service($evaluationApplication);
        $skipsReapplyWaitingPeriod = $evaluationService === PaidServiceEnum::DETAILED_REJECTION_FEEDBACK
            && ($evaluationStatus['payment_required'] || $evaluationStatus['is_purchased'])
            && $paidServices->detailed_rejection_feedback_skips_reapply_waiting_period;
        $data['evaluation_is_available'] = $evaluationStatus['can_view'];
        if ($skipsReapplyWaitingPeriod && $evaluationStatus['is_purchased'] && ! $data['is_blacklisted'] && ! $application->hasPendingQuiz()) {
            $data['can_reapply'] = true;
        }
        $data['evaluation_purchase'] = $evaluationService === null ? null : [
            'service' => $evaluationService->value,
            'price' => $evaluationService->price($paidServices),
            'is_purchased' => $evaluationStatus['is_purchased'],
            'payment_required' => $evaluationStatus['payment_required'],
            'includes_cv_review' => $evaluationService === PaidServiceEnum::DETAILED_REJECTION_FEEDBACK,
            'skips_reapply_waiting_period' => $skipsReapplyWaitingPeriod,
        ];
        $data['faqs'] = TalentReviewFaqResource::collection(
            $faqs->activeForScreen($data['screen_state']),
        )->resolve($request);
        $data['active_hiring_processes'] = $hiringProcesses->forUser($request->user());

        return ApiResponse::success($data);
    }

    /**
     * @urlParam slot integer required The available interview slot ID. Example: 1
     *
     * @response {"success":true,"message":"Your interview time has been confirmed successfully.","data":{"id":1,"type":"technical","status":"confirmed","available_slots":[],"selected_slot":{"id":1,"mode":"online","start":"2026-11-01T10:00:00.000000Z","end":"2026-11-01T11:00:00.000000Z","duration_minutes":60,"location":null,"latitude":null,"longitude":null,"status":"selected","is_selectable":false},"slot_history":[{"id":2,"mode":"online","start":"2026-11-02T10:00:00.000000Z","end":"2026-11-02T11:00:00.000000Z","duration_minutes":60,"location":null,"latitude":null,"longitude":null,"status":"expired","status_label":"Expired","is_selectable":false}],"meeting_url":"https://meet.google.com/abc-defg-hij","slot_rejections":{"used":0,"maximum":2,"remaining":2},"talent_reschedule_used_at":null,"actions":{"can_select_slot":false,"can_reject_all_slots":false,"can_cancel_and_reschedule":true,"can_join":true},"created_at":"2026-10-21T09:00:00.000000Z"}}
     * @response 409 scenario="Slot unavailable" {"success":false,"message":"This interview time is no longer available for selection."}
     */
    public function selectInterviewSlot(
        Request $request,
        int $slot,
        GetTalentProfileUseCase $profiles,
        TalentInterviewWorkflow $workflow,
    ): JsonResponse {
        $profile = $profiles->execute($request->user()->id);
        $interview = $workflow->selectSlot($profile, $slot);

        return ApiResponse::updated(
            new TalentInterviewResource($interview),
            __('talents.interview.slot_confirmed'),
        );
    }

    /**
     * @response {"success":true,"message":"The available interview times were rejected. The Qader team will provide new times.","data":{"id":1,"type":"technical","status":"awaiting_new_slots","available_slots":[],"selected_slot":null,"slot_history":[{"id":1,"mode":"online","start":"2026-11-01T10:00:00.000000Z","end":"2026-11-01T11:00:00.000000Z","duration_minutes":60,"location":null,"latitude":null,"longitude":null,"status":"rejected_by_talent","status_label":"Rejected by talent","is_selectable":false}],"meeting_url":null,"slot_rejections":{"used":1,"maximum":2,"remaining":1},"talent_reschedule_used_at":null,"actions":{"can_select_slot":false,"can_reject_all_slots":false,"can_cancel_and_reschedule":false,"can_join":false},"created_at":"2026-10-21T09:00:00.000000Z"}}
     * @response 409 scenario="Slots cannot be rejected" {"success":false,"message":"The available interview times can no longer be rejected."}
     */
    public function rejectInterviewSlots(
        RejectInterviewSlotsRequest $request,
        GetTalentProfileUseCase $profiles,
        TalentInterviewWorkflow $workflow,
    ): JsonResponse {
        $profile = $profiles->execute($request->user()->id);
        $interview = $workflow->rejectAllSlots($profile, $request->string('reason')->toString());

        return ApiResponse::updated(
            new TalentInterviewResource($interview),
            __('talents.interview.slots_rejected'),
        );
    }

    /**
     * @response {"success":true,"message":"Your interview was cancelled. The Qader team will provide new times.","data":{"id":1,"type":"technical","status":"awaiting_new_slots","available_slots":[],"selected_slot":null,"slot_history":[{"id":1,"mode":"online","start":"2026-11-01T10:00:00.000000Z","end":"2026-11-01T11:00:00.000000Z","duration_minutes":60,"location":null,"latitude":null,"longitude":null,"status":"cancelled","status_label":"Cancelled","is_selectable":false}],"meeting_url":null,"slot_rejections":{"used":0,"maximum":2,"remaining":2},"talent_reschedule_used_at":"2026-10-21T10:00:00.000000Z","actions":{"can_select_slot":false,"can_reject_all_slots":false,"can_cancel_and_reschedule":false,"can_join":false},"created_at":"2026-10-21T09:00:00.000000Z"}}
     * @response 409 scenario="Cancellation unavailable" {"success":false,"message":"This interview cannot be cancelled or the one reschedule chance has already been used."}
     */
    public function cancelInterview(
        Request $request,
        GetTalentProfileUseCase $profiles,
        TalentInterviewWorkflow $workflow,
    ): JsonResponse {
        $profile = $profiles->execute($request->user()->id);
        $interview = $workflow->cancelConfirmedSlot($profile);

        return ApiResponse::updated(
            new TalentInterviewResource($interview),
            __('talents.interview.cancelled'),
        );
    }
}
