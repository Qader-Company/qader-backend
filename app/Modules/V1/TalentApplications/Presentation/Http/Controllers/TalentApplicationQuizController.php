<?php

namespace App\Modules\V1\TalentApplications\Presentation\Http\Controllers;

use App\Facades\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\V1\TalentApplications\Application\Services\TalentApplicationQuizService;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Talent
 *
 * @subgroup Application Quiz
 */
class TalentApplicationQuizController extends Controller
{
    /**
     * Read the quiz. Before starting, the question count is limited by the current question bank and settings.
     *
     * @response 200 scenario="Before starting" {"success":true,"data":{"status":"not_started","questions_count":2,"duration_minutes":30,"remaining_seconds":null,"started_at":null,"expires_at":null,"submitted_at":null}}
     * @response 200 scenario="In progress" {"success":true,"data":{"status":"in_progress","questions_count":2,"duration_minutes":30,"remaining_seconds":1200,"started_at":"2026-12-31T10:00:00.000000Z","expires_at":"2026-12-31T10:30:00.000000Z","submitted_at":null,"questions":[{"id":12,"type":"multiple_choice","prompt":"Which HTTP status indicates a newly created resource?","options":["200","201"],"answer":1},{"id":18,"type":"text","prompt":"How would you prevent duplicate orders?","options":null,"answer":null}]}}
     * @response 200 scenario="Submitted" {"success":true,"data":{"status":"submitted","questions_count":2,"duration_minutes":30,"remaining_seconds":0,"started_at":"2026-12-31T10:00:00.000000Z","expires_at":"2026-12-31T10:30:00.000000Z","submitted_at":"2026-12-31T10:10:00.000000Z","questions":[{"id":12,"type":"multiple_choice","prompt":"Which HTTP status indicates a newly created resource?","options":["200","201"],"answer":1},{"id":18,"type":"text","prompt":"How would you prevent duplicate orders?","options":null,"answer":"Use an idempotency key."}]}}
     * @response 200 scenario="Expired and auto-submitted" {"success":true,"data":{"status":"expired","questions_count":2,"duration_minutes":30,"remaining_seconds":0,"started_at":"2026-12-31T10:00:00.000000Z","expires_at":"2026-12-31T10:30:00.000000Z","submitted_at":"2026-12-31T10:30:00.000000Z","questions":[{"id":12,"type":"multiple_choice","prompt":"Which HTTP status indicates a newly created resource?","options":["200","201"],"answer":1},{"id":18,"type":"text","prompt":"How would you prevent duplicate orders?","options":null,"answer":"Use an idempotency key."}]}}
     */
    public function show(Request $request, TalentApplication $application, TalentApplicationQuizService $quiz): JsonResponse
    {
        $this->authorizeOwnership($request, $application);
        $summary = $quiz->summary($application);
        abort_if($summary === null, 404);
        $attempt = $application->quizAttempt()->first();

        return ApiResponse::success($attempt === null ? $summary : $quiz->attemptData($attempt));
    }

    /**
     * Start or resume the single quiz attempt.
     *
     * @response 200 scenario="Quiz started" {"success":true,"data":{"status":"in_progress","questions_count":2,"duration_minutes":30,"remaining_seconds":1800,"started_at":"2026-12-31T10:00:00.000000Z","expires_at":"2026-12-31T10:30:00.000000Z","submitted_at":null,"questions":[{"id":12,"type":"multiple_choice","prompt":"Which HTTP status indicates a newly created resource?","options":["200","201"],"answer":null},{"id":18,"type":"text","prompt":"How would you prevent duplicate orders?","options":null,"answer":null}]}}
     */
    public function start(Request $request, TalentApplication $application, TalentApplicationQuizService $quiz): JsonResponse
    {
        $this->authorizeOwnership($request, $application);

        return ApiResponse::success($quiz->attemptData($quiz->start($application)));
    }

    /**
     * Save answers by question ID. Send a zero-based option index for multiple choice, a string for text, or null to clear.
     *
     * @bodyParam answers object[] required Answers to save. Each entry contains question_id and value. Example: [{"question_id":12,"value":0},{"question_id":18,"value":"Use an idempotency key."}]
     * @response 200 scenario="Answers saved" {"success":true,"data":{"status":"in_progress","questions_count":2,"duration_minutes":30,"remaining_seconds":1200,"started_at":"2026-12-31T10:00:00.000000Z","expires_at":"2026-12-31T10:30:00.000000Z","submitted_at":null,"questions":[{"id":12,"type":"multiple_choice","prompt":"Which HTTP status indicates a newly created resource?","options":["200","201"],"answer":1},{"id":18,"type":"text","prompt":"How would you prevent duplicate orders?","options":null,"answer":null}]}}
     * @response 409 scenario="Attempt closed" {"success":false,"message":"This quiz no longer accepts answers."}
     */
    public function saveAnswers(Request $request, TalentApplication $application, TalentApplicationQuizService $quiz): JsonResponse
    {
        $this->authorizeOwnership($request, $application);

        return ApiResponse::success($quiz->attemptData($quiz->save($application, $this->answers($request), submit: false)));
    }

    /**
     * Submit the attempt. Saved answers are retained. An optional answers array uses the same format as save answers.
     * Repeating submission returns the closed attempt and does not change the saved answers.
     *
     * @bodyParam answers object[] Optional final answers. Each entry contains question_id and value. Example: [{"question_id":12,"value":0},{"question_id":18,"value":"Use an idempotency key."}]
     * @response 200 scenario="Submitted successfully" {"success":true,"data":{"status":"submitted","questions_count":2,"duration_minutes":30,"remaining_seconds":0,"started_at":"2026-12-31T10:00:00.000000Z","expires_at":"2026-12-31T10:30:00.000000Z","submitted_at":"2026-12-31T10:10:00.000000Z","questions":[{"id":12,"type":"multiple_choice","prompt":"Which HTTP status indicates a newly created resource?","options":["200","201"],"answer":1},{"id":18,"type":"text","prompt":"How would you prevent duplicate orders?","options":null,"answer":"Use an idempotency key."}]}}
     * @response 200 scenario="Already expired" {"success":true,"data":{"status":"expired","questions_count":2,"duration_minutes":30,"remaining_seconds":0,"started_at":"2026-12-31T10:00:00.000000Z","expires_at":"2026-12-31T10:30:00.000000Z","submitted_at":"2026-12-31T10:30:00.000000Z","questions":[{"id":12,"type":"multiple_choice","prompt":"Which HTTP status indicates a newly created resource?","options":["200","201"],"answer":1},{"id":18,"type":"text","prompt":"How would you prevent duplicate orders?","options":null,"answer":"Use an idempotency key."}]}}
     * @response 409 scenario="Quiz not started" {"success":false,"message":"Start the quiz before saving answers."}
     */
    public function submit(Request $request, TalentApplication $application, TalentApplicationQuizService $quiz): JsonResponse
    {
        $this->authorizeOwnership($request, $application);

        return ApiResponse::success($quiz->attemptData($quiz->save($application, $this->answers($request), submit: true)));
    }

    private function authorizeOwnership(Request $request, TalentApplication $application): void
    {
        abort_unless($application->talent()->where('user_id', $request->user()->id)->whereNull('deleted_at')->exists(), 404);
    }

    private function answers(Request $request): array
    {
        return $request->validate([
            'answers' => ['sometimes', 'array', 'list', 'max:100'],
            'answers.*' => ['array:question_id,value'],
            'answers.*.question_id' => ['required', 'integer', 'distinct'],
            'answers.*.value' => ['present'],
        ])['answers'] ?? [];
    }
}
