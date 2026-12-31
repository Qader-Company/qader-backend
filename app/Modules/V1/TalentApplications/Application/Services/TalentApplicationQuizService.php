<?php

namespace App\Modules\V1\TalentApplications\Application\Services;

use App\Modules\V1\Admins\Domain\Models\Admin;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplicationQuizAttempt;
use App\Modules\V1\TalentApplications\Domain\Models\TalentQuizQuestion;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Settings\TalentEvaluationSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TalentApplicationQuizService
{
    public function __construct(private readonly TalentEvaluationSettings $settings) {}

    public function setRequirement(int $applicationId, Admin $admin, bool $required): void
    {
        DB::transaction(function () use ($applicationId, $admin, $required): void {
            $application = TalentApplication::query()->lockForUpdate()->findOrFail($applicationId);
            abort_unless((int) $application->assigned_admin_id === (int) $admin->id, 403);

            if ($application->quiz_required === $required) {
                return;
            }

            abort_if(
                $application->quizAttempt()->exists()
                || ($required && $application->status !== TalentApplicationStatusEnum::UNDER_REVIEW),
                409,
                __('talents.quiz.requirement_not_editable'),
            );
            if ($required) {
                abort_unless($this->questions($application)->exists(), 409, __('talents.quiz.no_questions'));
            }

            $application->update(['quiz_required' => $required]);
            $application->events()->create([
                'admin_id' => $admin->id,
                'action' => 'quiz_requirement_updated',
                'data' => ['quiz_required' => $required],
                'created_at' => now(),
            ]);
        });
    }

    public function start(TalentApplication $application): TalentApplicationQuizAttempt
    {
        return DB::transaction(function () use ($application): TalentApplicationQuizAttempt {
            $application = TalentApplication::query()->lockForUpdate()->findOrFail($application->id);
            abort_unless($application->quiz_required, 409, __('talents.quiz.not_required'));

            $attempt = $application->quizAttempt()->first();
            if ($attempt !== null) {
                $this->expireDue((int) $application->id);

                return $attempt->refresh();
            }

            $questions = $this->questions($application)
                ->inRandomOrder()
                ->limit($this->settings->quiz_max_questions)
                ->get(['id', 'type', 'prompt', 'options', 'correct_option_index']);
            abort_if($questions->isEmpty(), 409, __('talents.quiz.no_questions'));

            $startedAt = now()->startOfSecond();

            return $application->quizAttempt()->create([
                'questions' => $questions->toArray(),
                'answers' => [],
                'started_at' => $startedAt,
                'expires_at' => $startedAt->copy()->addMinutes($this->settings->quiz_duration_minutes),
            ]);
        });
    }

    public function save(TalentApplication $application, array $answers, bool $submit): TalentApplicationQuizAttempt
    {
        $this->expireDue((int) $application->id);

        return DB::transaction(function () use ($application, $answers, $submit): TalentApplicationQuizAttempt {
            $attempt = $application->quizAttempt()->lockForUpdate()->first();
            abort_if($attempt === null, 409, __('talents.quiz.not_started'));

            if ($submit && $attempt->submitted_at !== null) {
                return $attempt;
            }
            abort_if($attempt->submitted_at !== null || ! $attempt->expires_at->isFuture(), 409, __('talents.quiz.closed'));

            $questions = collect($attempt->questions)->keyBy('id');
            $saved = $attempt->answers;
            foreach ($answers as $index => $answer) {
                $question = $questions->get($answer['question_id']);
                $value = $answer['value'];
                $valid = $question !== null && (
                    $value === null || ($question['type'] === 'text'
                        ? is_string($value) && mb_strlen($value) <= 10000
                        : is_int($value) && array_key_exists($value, $question['options']))
                );
                if (! $valid) {
                    throw ValidationException::withMessages(["answers.{$index}.value" => [__('talents.quiz.invalid_answer')]]);
                }
                if ($value === null) {
                    unset($saved[$answer['question_id']]);
                } else {
                    $saved[$answer['question_id']] = $value;
                }
            }

            $submittedAt = now();
            abort_unless($submittedAt->lt($attempt->expires_at), 409, __('talents.quiz.closed'));
            $attempt->update([
                'answers' => $saved,
                'submitted_at' => $submit ? $submittedAt : null,
            ]);

            return $attempt->refresh();
        });
    }

    public function expireDue(?int $applicationId = null): void
    {
        TalentApplicationQuizAttempt::query()
            ->when($applicationId !== null, fn (Builder $query) => $query->where('application_id', $applicationId))
            ->whereNull('submitted_at')
            ->where('expires_at', '<=', now())
            ->update(['submitted_at' => DB::raw('expires_at')]);
    }

    public function summary(TalentApplication $application): ?array
    {
        if (! $application->quiz_required) {
            return null;
        }

        $this->expireDue((int) $application->id);
        $attempt = $application->quizAttempt()->first();

        if ($attempt !== null) {
            return $this->attemptSummary($attempt);
        }

        return [
            'status' => 'not_started',
            'questions_count' => min($this->questions($application)->count(), $this->settings->quiz_max_questions),
            'duration_minutes' => $this->settings->quiz_duration_minutes,
            'remaining_seconds' => null,
            'started_at' => null,
            'expires_at' => null,
            'submitted_at' => null,
        ];
    }

    private function attemptSummary(TalentApplicationQuizAttempt $attempt): array
    {
        return [
            'status' => match (true) {
                $attempt->submitted_at === null => 'in_progress',
                $attempt->submitted_at->equalTo($attempt->expires_at) => 'expired',
                default => 'submitted',
            },
            'questions_count' => count($attempt->questions),
            'duration_minutes' => (int) $attempt->started_at->diffInMinutes($attempt->expires_at),
            'remaining_seconds' => $attempt->submitted_at === null
                ? max(0, $attempt->expires_at->timestamp - now()->timestamp)
                : 0,
            'started_at' => $attempt->started_at,
            'expires_at' => $attempt->expires_at,
            'submitted_at' => $attempt->submitted_at,
        ];
    }

    public function attemptData(TalentApplicationQuizAttempt $attempt, bool $admin = false): array
    {
        return [
            ...$this->attemptSummary($attempt),
            'questions' => array_map(function (array $question) use ($attempt, $admin): array {
                $answer = $attempt->answers[$question['id']] ?? null;
                if (! $admin) {
                    return Arr::except($question, ['correct_option_index']) + ['answer' => $answer];
                }

                return $question + [
                    'answer' => $answer,
                    'is_correct' => $question['type'] === 'multiple_choice' && $attempt->submitted_at !== null
                        ? $answer === $question['correct_option_index']
                        : null,
                ];
            }, $attempt->questions),
        ];
    }

    private function questions(TalentApplication $application): Builder
    {
        $jobTitleId = data_get($application->submission_snapshot, 'sections.skills-and-experiences.job_title.id')
            ?? $application->talent()->value('job_title_id');

        return TalentQuizQuestion::query()->where('job_title_id', $jobTitleId)->where('is_active', true);
    }
}
