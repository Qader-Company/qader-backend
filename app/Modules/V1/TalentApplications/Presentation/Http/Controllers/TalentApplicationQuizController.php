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
    public function show(Request $request, TalentApplication $application, TalentApplicationQuizService $quiz): JsonResponse
    {
        $this->authorizeOwnership($request, $application);
        $summary = $quiz->summary($application);
        abort_if($summary === null, 404);
        $attempt = $application->quizAttempt()->first();

        return ApiResponse::success($attempt === null ? $summary : $quiz->attemptData($attempt));
    }

    public function start(Request $request, TalentApplication $application, TalentApplicationQuizService $quiz): JsonResponse
    {
        $this->authorizeOwnership($request, $application);

        return ApiResponse::success($quiz->attemptData($quiz->start($application)));
    }

    /**
     * Save answers by question ID. Send a zero-based option index for multiple choice, a string for text, or null to clear.
     *
     * @bodyParam answers object[] required Answers to save.
     * @bodyParam answers[].question_id integer required Question ID. Example: 1
     * @bodyParam answers[].value mixed The answer or null. Example: 0
     */
    public function saveAnswers(Request $request, TalentApplication $application, TalentApplicationQuizService $quiz): JsonResponse
    {
        $this->authorizeOwnership($request, $application);

        return ApiResponse::success($quiz->attemptData($quiz->save($application, $this->answers($request), submit: false)));
    }

    /**
     * Submit the attempt. Saved answers are retained. An optional answers array uses the same format as save answers.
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
