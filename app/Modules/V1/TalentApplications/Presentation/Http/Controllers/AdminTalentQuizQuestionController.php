<?php

namespace App\Modules\V1\TalentApplications\Presentation\Http\Controllers;

use App\Facades\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\V1\TalentApplications\Domain\Models\TalentQuizQuestion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @group Admin
 *
 * @subgroup Talent Quiz Question Bank
 */
class AdminTalentQuizQuestionController extends Controller
{
    /**
     * @queryParam job_title_id integer Filter by job title. Example: 10
     * @queryParam per_page integer Questions per page. Example: 20
     */
    public function index(Request $request): JsonResponse
    {
        $filters = validator($request->query(), [
            'job_title_id' => ['sometimes', 'integer', 'exists:job_titles,id'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ])->validate();
        $questions = TalentQuizQuestion::query()
            ->when(isset($filters['job_title_id']), fn (Builder $query) => $query->where('job_title_id', $filters['job_title_id']))
            ->latest('id')
            ->paginate($filters['per_page'] ?? 20);

        return ApiResponse::success([
            'questions' => $questions->items(),
            'meta' => [
                'current_page' => $questions->currentPage(),
                'last_page' => $questions->lastPage(),
                'per_page' => $questions->perPage(),
                'total' => $questions->total(),
            ],
        ]);
    }

    public function show(TalentQuizQuestion $quizQuestion): JsonResponse
    {
        return ApiResponse::success($quizQuestion);
    }

    /**
     * @bodyParam job_title_id integer required Job title ID. Example: 10
     * @bodyParam type string required multiple_choice or text. Example: multiple_choice
     * @bodyParam prompt string required Question text. Example: Which number is even?
     * @bodyParam options string[] Required for multiple_choice. Example: ["3","4"]
     * @bodyParam correct_option_index integer Required for multiple_choice. Zero-based index in options. Example: 1
     * @bodyParam is_active boolean Whether the question is available for new quizzes. Example: true
     */
    public function store(Request $request): JsonResponse
    {
        return ApiResponse::created(TalentQuizQuestion::query()->create($this->validated($request))->refresh());
    }

    public function update(Request $request, TalentQuizQuestion $quizQuestion): JsonResponse
    {
        $quizQuestion->update($this->validated($request));

        return ApiResponse::updated($quizQuestion->refresh());
    }

    public function destroy(TalentQuizQuestion $quizQuestion): JsonResponse
    {
        $quizQuestion->delete();

        return ApiResponse::deleted();
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'job_title_id' => ['required', 'integer', Rule::exists('job_titles', 'id')->whereNull('deleted_at')],
            'type' => ['required', Rule::in(['multiple_choice', 'text'])],
            'prompt' => ['required', 'string', 'max:4000'],
            'options' => ['exclude_unless:type,multiple_choice', 'required', 'array', 'list', 'min:2', 'max:10'],
            'options.*' => ['required', 'string', 'distinct', 'max:1000'],
            'correct_option_index' => ['exclude_unless:type,multiple_choice', 'required', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if ($data['type'] === 'multiple_choice' && ! array_key_exists((int) $data['correct_option_index'], $data['options'])) {
            throw ValidationException::withMessages(['correct_option_index' => [__('talents.quiz.invalid_answer')]]);
        }

        return $data + ['options' => null, 'correct_option_index' => null];
    }
}
