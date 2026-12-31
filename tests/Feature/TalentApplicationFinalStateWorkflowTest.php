<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiKey;
use App\Modules\V1\AccessControl\Domain\Models\Role;
use App\Modules\V1\Admins\Domain\Models\Admin;
use App\Modules\V1\JobTitles\Domain\Models\JobTitle;
use App\Modules\V1\TalentApplications\Application\Contracts\InterviewCalendarGatewayInterface;
use App\Modules\V1\TalentApplications\Application\Data\CalendarMeetingData;
use App\Modules\V1\TalentApplications\Application\Services\AdminInterviewWorkflow;
use App\Modules\V1\TalentApplications\Application\Services\AdminTalentStateService;
use App\Modules\V1\TalentApplications\Application\Services\InterviewStateSynchronizer;
use App\Modules\V1\TalentApplications\Application\Services\TalentApplicationQueryService;
use App\Modules\V1\TalentApplications\Application\Services\TalentApplicationReviewWorkflow;
use App\Modules\V1\TalentApplications\Application\Services\TalentInterviewWorkflow;
use App\Modules\V1\TalentApplications\Domain\Models\InterviewSlot;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\InterviewStatusEnum;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use App\Settings\TalentEvaluationSettings;
use Database\Seeders\AdminRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Support\SeedsPaidServiceSettings;
use Tests\TestCase;

class TalentApplicationFinalStateWorkflowTest extends TestCase
{
    use RefreshDatabase;
    use SeedsPaidServiceSettings;

    public function test_required_quiz_hides_admin_acceptance_until_the_single_attempt_expires(): void
    {
        $this->withoutMiddleware(CheckApiKey::class);
        $this->seed([PermissionSeeder::class, AdminRoleSeeder::class]);
        $admin = $this->createAdmin('quiz.reviewer@example.test');
        [$talent, $application] = $this->createTalentApplication();
        $title = JobTitle::query()->create(['name' => 'Quiz Developer', 'is_active' => true]);
        $talent->update(['job_title_id' => $title->id]);
        $this->seedPaidServiceSettings();
        TalentEvaluationSettings::fake([
            'interview_slot_rejection_limit' => 2,
            'confirmed_interview_reschedule_limit' => 1,
            'quiz_max_questions' => 20,
            'quiz_duration_minutes' => 30,
        ]);

        Sanctum::actingAs($admin->user()->firstOrFail(), ['access', 'admin']);
        $adminUrl = "/api/v1/admin/talent-applications/{$application->id}";
        $question = $this->postJson('/api/v1/admin/talent-applications/quiz-questions', [
            'job_title_id' => $title->id,
            'type' => 'multiple_choice',
            'prompt' => 'Select the first option.',
            'options' => ['First', 'Second'],
            'correct_option_index' => 0,
        ])->assertCreated()->json('data.id');
        $this->postJson($adminUrl.'/start-review')->assertOk();
        $this->patchJson($adminUrl.'/quiz-requirement', ['quiz_required' => true])
            ->assertOk()
            ->assertJsonPath('data.quiz_required', true);
        $this->patchJson($adminUrl.'/interview-requirement', ['interview_required' => false])->assertOk();
        app(TalentApplicationReviewWorkflow::class)->saveEvaluation($application->id, ['technical_skills_rating' => 4], $admin);
        $this->postJson($adminUrl.'/accept')->assertOk()->assertJsonPath('data.status', 'accepted');

        Sanctum::actingAs($talent->user()->firstOrFail(), ['access', 'talent']);
        $this->getJson('/api/v1/talent/onboarding/application')
            ->assertOk()
            ->assertJsonPath('data.status', 'under_review')
            ->assertJsonPath('data.screen_state', 'quiz_required');

        $quizUrl = "/api/v1/talent/application/{$application->id}/quiz";
        $this->getJson($quizUrl)
            ->assertOk()
            ->assertJsonPath('data.status', 'not_started')
            ->assertJsonPath('data.questions_count', 1)
            ->assertJsonPath('data.duration_minutes', 30)
            ->assertJsonPath('data.remaining_seconds', null)
            ->assertJsonMissingPath('data.questions');
        $this->freezeSecond();
        $deadline = $this->postJson($quizUrl.'/start')
            ->assertOk()
            ->assertJsonCount(1, 'data.questions')
            ->assertJsonMissingPath('data.questions.0.correct_option_index')
            ->assertJsonPath('data.remaining_seconds', 1800)
            ->assertJsonPath('data.expires_at', now()->addMinutes(30)->toISOString())
            ->json('data.expires_at');
        $this->postJson($quizUrl.'/start')->assertOk()->assertJsonPath('data.expires_at', $deadline);
        $this->patchJson($quizUrl.'/answers', [
            'answers' => [['question_id' => $question, 'value' => '0']],
        ])->assertUnprocessable();
        $this->patchJson($quizUrl.'/answers', [
            'answers' => [['question_id' => $question, 'value' => 0]],
        ])->assertOk();
        $this->travel(1)->minutes();
        $this->getJson('/api/v1/talent/application')
            ->assertOk()
            ->assertJsonPath('data.quiz.expires_at', $deadline)
            ->assertJsonPath('data.quiz.remaining_seconds', 1740);
        $this->travel(30)->minutes();
        $this->getJson($quizUrl)
            ->assertOk()
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.remaining_seconds', 0)
            ->assertJsonPath('data.questions.0.answer', 0);
        $this->postJson($quizUrl.'/submit')->assertOk()->assertJsonPath('data.status', 'expired');
        $this->postJson($quizUrl.'/start')->assertOk()->assertJsonPath('data.status', 'expired');
        $this->patchJson($quizUrl.'/answers', [
            'answers' => [['question_id' => $question, 'value' => 1]],
        ])->assertConflict();
        $this->getJson('/api/v1/talent/onboarding/application')->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->assertDatabaseCount('talent_application_quiz_attempts', 1);
    }

    public function test_reviewer_can_disable_interviews_and_accept_after_profile_evaluation(): void
    {
        $this->withoutMiddleware(CheckApiKey::class);
        $this->seed([PermissionSeeder::class, AdminRoleSeeder::class]);
        $admin = $this->createAdmin('profile.reviewer@example.test');
        [, $application] = $this->createTalentApplication();
        Sanctum::actingAs($admin->user()->firstOrFail(), ['access', 'admin']);

        $url = "/api/v1/admin/talent-applications/{$application->id}";
        $this->postJson($url.'/start-review')
            ->assertOk()
            ->assertJsonPath('data.interview_required', true);
        $this->postJson($url.'/accept')->assertConflict();
        $this->patchJson($url.'/interview-requirement', ['interview_required' => false])
            ->assertOk()
            ->assertJsonPath('data.interview_required', false)
            ->assertJsonPath('data.available_actions', fn (array $actions) => ! in_array('schedule_interview', $actions, true));
        $this->postJson($url.'/accept')->assertConflict();

        $review = app(TalentApplicationReviewWorkflow::class);
        $review->saveEvaluation($application->id, ['technical_skills_rating' => 4], $admin);
        $this->postJson($url.'/schedule-interview', [
            'type' => 'technical',
            'interviewer_admin_ids' => [$admin->id],
            'slots' => [
                ['mode' => 'online', 'start' => now()->addHour()->toISOString()],
                ['mode' => 'online', 'start' => now()->addHours(2)->toISOString()],
            ],
        ])->assertConflict();
        $this->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.available_actions', fn (array $actions) => in_array('accept', $actions, true) && in_array('reject', $actions, true));

        $this->postJson($url.'/accept')
            ->assertOk()
            ->assertJsonPath('data.status', 'accepted')
            ->assertJsonPath('data.interview', null);
        $this->patchJson($url.'/interview-requirement', ['interview_required' => true])->assertConflict();
        $this->assertDatabaseMissing('interviews', ['application_id' => $application->id]);
    }

    public function test_interview_reaches_acceptance_and_blacklist_actions_preserve_the_application_decision(): void
    {
        $this->seed([PermissionSeeder::class, AdminRoleSeeder::class]);
        $this->app->instance(InterviewCalendarGatewayInterface::class, new FinalStateFakeCalendarGateway);

        $admin = $this->createAdmin('platform.admin@example.test');
        $otherAdmin = $this->createAdmin('other.admin@example.test');
        [$talent, $application] = $this->createTalentApplication();
        $review = app(TalentApplicationReviewWorkflow::class);
        $review->startReview($application->id, $admin);
        $review->saveEvaluation($application->id, [
            'technical_skills_rating' => 4,
            'communication_skills_rating' => 4,
            'problem_solving_rating' => 4,
            'soft_skills_rating' => 4,
            'tips' => [],
        ], $admin);

        $start = now()->addHour()->startOfMinute();
        $interview = $review->scheduleInterview($application->id, [
            'type' => 'technical',
            'interviewer_admin_ids' => [$admin->id],
            'slots' => [
                ['mode' => 'online', 'start' => $start->toISOString()],
                ['mode' => 'online', 'start' => $start->copy()->addHours(2)->toISOString()],
            ],
        ], $admin);
        $slot = $interview->slots->firstOrFail();
        app(TalentInterviewWorkflow::class)->selectSlot($talent->load('user'), $slot->id);

        Carbon::setTestNow($start);
        $workflow = app(AdminInterviewWorkflow::class);
        $inProgress = $workflow->start($interview->id, $admin);
        $this->assertSame(InterviewStatusEnum::IN_PROGRESS, $inProgress->status);
        $this->assertDatabaseHas('talent_application_events', [
            'application_id' => $application->id,
            'admin_id' => $admin->id,
            'action' => 'interview_started',
        ]);

        Carbon::setTestNow($slot->ends_at);
        $completed = app(InterviewStateSynchronizer::class)->synchronize($interview);
        $this->assertSame(InterviewStatusEnum::COMPLETED, $completed->status);

        try {
            $workflow->saveEvaluation($interview->id, [
                'technical_skills_rating' => 5,
                'communication_skills_rating' => 4,
                'problem_solving_rating' => 5,
                'soft_skills_rating' => 4,
                'final_feedback' => 'Must not be saved by another admin.',
            ], $otherAdmin);
            $this->fail('A non-responsible admin managed the interview.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(__('talents.interview.responsible_admin_required'), $exception->getMessage());
        }

        $workflow->saveEvaluation($interview->id, [
            'technical_skills_rating' => 5,
            'communication_skills_rating' => 4,
            'problem_solving_rating' => 5,
            'soft_skills_rating' => 4,
            'hr_report' => null,
            'technical_report' => 'Strong technical performance.',
            'psychology_report' => null,
            'final_feedback' => 'Recommended for acceptance.',
        ], $admin);

        $application = app(TalentApplicationQueryService::class)->findForDetails($application->id);
        $actions = app(TalentApplicationQueryService::class)->availableActions(
            $application,
            $admin->user()->firstOrFail(),
            $admin,
        );
        $this->assertContains('accept', $actions);
        $this->assertContains('reject', $actions);
        $this->assertContains('schedule_another_interview', $actions);

        $accepted = $workflow->accept($application->id, $admin);
        $this->assertSame(TalentApplicationStatusEnum::ACCEPTED, $accepted->status);

        $states = app(AdminTalentStateService::class);
        $blacklisted = $states->addToBlacklist($talent->id, 'Policy violation.', $admin);
        $this->assertSame('accepted', $blacklisted->status->value);
        $this->assertSame(['remove_from_blacklist'], $blacklisted->available_actions);
        $this->assertDatabaseHas('talent_blacklist_entries', [
            'application_id' => $application->id,
            'removed_at' => null,
        ]);

        $restored = $states->removeFromBlacklist($talent->id, null, $admin);
        $this->assertSame('accepted', $restored->status->value);
        $this->assertContains('add_to_blacklist', $restored->available_actions);
        $this->assertDatabaseMissing('talent_blacklist_entries', [
            'application_id' => $application->id,
            'removed_at' => null,
        ]);

        Carbon::setTestNow();
    }

    private function createAdmin(string $email): Admin
    {
        $user = User::query()->create([
            'first_name' => 'Platform',
            'last_name' => 'Admin',
            'email' => $email,
            'password' => 'Password123!',
            'type' => PortalTypeEnum::ADMIN,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $user->syncRoles([
            Role::query()->where('name', 'admin')->where('portal', PortalTypeEnum::ADMIN->value)->firstOrFail(),
        ]);

        return Admin::query()->create(['user_id' => $user->id]);
    }

    /** @return array{Talent, TalentApplication} */
    private function createTalentApplication(): array
    {
        $user = User::query()->create([
            'first_name' => 'Talent',
            'last_name' => 'Candidate',
            'email' => 'candidate@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $talent = Talent::query()->create(['user_id' => $user->id]);
        $application = TalentApplication::query()->create([
            'talent_id' => $talent->id,
            'status' => TalentApplicationStatusEnum::SUBMITTED,
            'submitted_at' => now(),
            'submission_snapshot' => ['user' => ['email' => $user->email]],
            'profile_completion_at_submission' => 100,
            'snapshot_version' => 1,
            'snapshot_captured_at' => now(),
        ]);

        return [$talent, $application];
    }
}

class FinalStateFakeCalendarGateway implements InterviewCalendarGatewayInterface
{
    public function createOnlineMeeting(InterviewSlot $slot, string $summary, array $attendeeEmails): CalendarMeetingData
    {
        return new CalendarMeetingData('final-state-event', 'https://meet.google.com/final-state');
    }

    public function deleteEvent(string $eventId): void {}
}
