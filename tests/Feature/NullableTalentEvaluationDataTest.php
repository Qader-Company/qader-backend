<?php

namespace Tests\Feature;

use App\Modules\V1\Admins\Domain\Models\Admin;
use App\Modules\V1\TalentApplications\Domain\Models\Interview;
use App\Modules\V1\TalentApplications\Domain\Models\InterviewEvaluation;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\Models\TalentEvaluation;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\InterviewStatusEnum;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\TalentApplications\Presentation\Http\Requests\SaveInterviewEvaluationRequest;
use App\Modules\V1\TalentApplications\Presentation\Http\Requests\SaveTalentEvaluationRequest;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class NullableTalentEvaluationDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_application_and_interview_evaluation_data_can_be_null(): void
    {
        [$admin, $application] = $this->evaluationContext();

        $this->assertTrue(Validator::make([], (new SaveTalentEvaluationRequest)->rules())->passes());
        $this->assertTrue(Validator::make([], (new SaveInterviewEvaluationRequest)->rules())->passes());

        $applicationEvaluation = TalentEvaluation::query()->create([
            'application_id' => $application->id,
            'evaluator_admin_id' => $admin->id,
        ]);

        $interview = Interview::query()->create([
            'application_id' => $application->id,
            'round_number' => 1,
            'type' => 'technical',
            'status' => InterviewStatusEnum::COMPLETED,
            'created_by_admin_id' => $admin->id,
        ]);
        $interviewEvaluation = InterviewEvaluation::query()->create([
            'interview_id' => $interview->id,
            'evaluator_admin_id' => $admin->id,
        ]);

        $this->assertNull($applicationEvaluation->technical_skills_rating);
        $this->assertNull($applicationEvaluation->averageRating());
        $this->assertNull($interviewEvaluation->final_feedback);
        $this->assertNull($interviewEvaluation->averageRating());
        $this->assertNull($interviewEvaluation->overallScore());
    }

    public function test_average_uses_only_the_ratings_that_were_provided(): void
    {
        $evaluation = new TalentEvaluation([
            'technical_skills_rating' => 4,
            'communication_skills_rating' => 2,
            'problem_solving_rating' => null,
            'soft_skills_rating' => null,
        ]);

        $this->assertSame(3.0, $evaluation->averageRating());
    }

    /** @return array{Admin, TalentApplication} */
    private function evaluationContext(): array
    {
        $adminUser = User::query()->create([
            'first_name' => 'Evaluation',
            'last_name' => 'Admin',
            'email' => 'nullable-evaluation-admin@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::ADMIN,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $admin = Admin::query()->create(['user_id' => $adminUser->id]);

        $talentUser = User::query()->create([
            'first_name' => 'Evaluation',
            'last_name' => 'Talent',
            'email' => 'nullable-evaluation-talent@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $talent = Talent::query()->create(['user_id' => $talentUser->id]);
        $application = TalentApplication::query()->create([
            'talent_id' => $talent->id,
            'status' => TalentApplicationStatusEnum::UNDER_REVIEW,
            'submitted_at' => now(),
            'submission_snapshot' => [],
            'profile_completion_at_submission' => 100,
            'snapshot_version' => 1,
            'snapshot_captured_at' => now(),
        ]);

        return [$admin, $application];
    }
}
