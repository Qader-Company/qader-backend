<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiKey;
use App\Modules\V1\Admins\Domain\Models\Admin;
use App\Modules\V1\Payments\Domain\Models\Payment;
use App\Modules\V1\Payments\Domain\ValueObjects\PaidServiceEnum;
use App\Modules\V1\Payments\Domain\ValueObjects\PaymentStatusEnum;
use App\Modules\V1\TalentApplications\Application\UseCases\CreateTalentApplicationUseCase;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\Models\TalentEvaluation;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use App\Settings\PaidServicesSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SeedsPaidServiceSettings;
use Tests\TestCase;

class TalentEvaluationReadTest extends TestCase
{
    use RefreshDatabase;
    use SeedsPaidServiceSettings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(CheckApiKey::class);
    }

    public function test_profile_exposes_evaluation_only_after_payment_without_embedding_the_evaluation(): void
    {
        $this->seedPaidServiceSettings(['profile_expert_review_payment_required' => true]);
        [$user, $talent, $application] = $this->createEvaluatedTalent();
        Sanctum::actingAs($user, ['access', 'talent']);

        $this->getJson('/api/v1/talent/profile')
            ->assertOk()
            ->assertJsonPath('data.evaluation_is_available', false);

        $this->getJson('/api/v1/talent/application')
            ->assertOk()
            ->assertJsonPath('data.evaluation_is_available', false)
            ->assertJsonPath('data.evaluation_purchase.service', 'profile_expert_review')
            ->assertJsonPath('data.evaluation_purchase.price.amount', '10.0000')
            ->assertJsonPath('data.evaluation_purchase.price.currency', 'USD')
            ->assertJsonPath('data.evaluation_purchase.is_purchased', false)
            ->assertJsonPath('data.evaluation_purchase.includes_cv_review', false)
            ->assertJsonPath('data.evaluation_purchase.skips_reapply_waiting_period', false);

        $this->recordPaidEvaluation($user, $talent, $application);

        $this->getJson('/api/v1/talent/profile')
            ->assertOk()
            ->assertJsonPath('data.evaluation_is_available', true)
            ->assertJsonMissingPath('data.evaluation');

        $this->getJson('/api/v1/talent/application')
            ->assertOk()
            ->assertJsonPath('data.id', $application->id)
            ->assertJsonPath('data.evaluation_is_available', true)
            ->assertJsonPath('data.evaluation_purchase.is_purchased', true)
            ->assertJsonMissingPath('data.evaluation');
    }

    public function test_talent_can_read_the_dedicated_evaluation_after_payment(): void
    {
        $this->seedPaidServiceSettings(['profile_expert_review_payment_required' => true]);
        [$user, $talent, $application] = $this->createEvaluatedTalent();
        Sanctum::actingAs($user, ['access', 'talent']);
        $this->recordPaidEvaluation($user, $talent, $application);

        $this->getJson('/api/v1/talent/profile/evaluation')
            ->assertOk()
            ->assertJsonPath('data.application_id', $application->id)
            ->assertJsonPath('data.profile_review.ratings.technical_skills', 4)
            ->assertJsonPath('data.profile_review.average_rating', 4.25)
            ->assertJsonPath('data.interview_reviews', []);
    }

    public function test_rejected_evaluation_exposes_cv_review_and_the_admin_controlled_reapply_benefit(): void
    {
        $this->seedPaidServiceSettings(['detailed_rejection_feedback_payment_required' => true]);
        [$user, $talent, $application] = $this->createEvaluatedTalent(TalentApplicationStatusEnum::REJECTED);
        $settings = app(PaidServicesSettings::class);
        $settings->detailed_rejection_feedback_skips_reapply_waiting_period = true;
        $settings->save();
        Sanctum::actingAs($user, ['access', 'talent']);

        $this->getJson('/api/v1/talent/application')
            ->assertOk()
            ->assertJsonPath('data.evaluation_purchase.service', 'detailed_rejection_feedback')
            ->assertJsonPath('data.evaluation_purchase.includes_cv_review', true)
            ->assertJsonPath('data.evaluation_purchase.skips_reapply_waiting_period', true)
            ->assertJsonPath('data.can_reapply', false);

        $this->recordPaidEvaluation($user, $talent, $application);

        $this->getJson('/api/v1/talent/application')
            ->assertOk()
            ->assertJsonPath('data.evaluation_purchase.is_purchased', true)
            ->assertJsonPath('data.can_reapply', true);

        $newAttempt = app(CreateTalentApplicationUseCase::class)->execute($talent->load('user'));
        $this->assertNotSame($application->id, $newAttempt->id);
        $this->assertSame(TalentApplicationStatusEnum::SUBMITTED, $newAttempt->status);
    }

    public function test_free_rejection_feedback_is_accessible_without_a_purchase_or_early_reapplication(): void
    {
        $this->seedPaidServiceSettings(['detailed_rejection_feedback_skips_reapply_waiting_period' => true]);
        [$user, $talent, $application] = $this->createEvaluatedTalent(TalentApplicationStatusEnum::REJECTED);
        Sanctum::actingAs($user, ['access', 'talent']);

        $this->getJson('/api/v1/talent/application')
            ->assertOk()
            ->assertJsonPath('data.evaluation_is_available', true)
            ->assertJsonPath('data.evaluation_purchase.payment_required', false)
            ->assertJsonPath('data.evaluation_purchase.is_purchased', false)
            ->assertJsonPath('data.evaluation_purchase.skips_reapply_waiting_period', false)
            ->assertJsonPath('data.can_reapply', false);
        $this->getJson('/api/v1/talent/profile/evaluation')->assertOk();
        $this->postJson("/api/v1/talent/applications/{$application->id}/evaluation/checkout")->assertConflict();
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame($application->id, app(CreateTalentApplicationUseCase::class)->execute($talent->load('user'))->id);
    }

    public function test_evaluation_endpoint_returns_not_found_until_an_evaluation_exists(): void
    {
        $user = $this->createTalentUser('without-evaluation@example.test');
        Talent::query()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user, ['access', 'talent']);

        $this->getJson('/api/v1/talent/profile/evaluation')
            ->assertNotFound()
            ->assertJsonPath('message', __('talents.evaluation.not_available'));
    }

    public function test_talent_can_deactivate_and_reactivate_the_profile_without_disabling_the_account(): void
    {
        $user = $this->createTalentUser('profile-status@example.test');
        $talent = Talent::query()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user, ['access', 'talent']);

        $this->patchJson('/api/v1/talent/profile/status', ['is_profile_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_profile_active', false);

        $this->assertFalse($talent->refresh()->is_profile_active);
        $this->assertTrue($user->refresh()->is_active);
        $this->getJson('/api/v1/talent/profile')
            ->assertOk()
            ->assertJsonPath('data.is_profile_active', false);

        $this->patchJson('/api/v1/talent/profile/status', ['is_profile_active' => true])
            ->assertOk()
            ->assertJsonPath('data.is_profile_active', true);

        $this->assertTrue($talent->refresh()->is_profile_active);
    }

    /** @return array{User, Talent, TalentApplication} */
    private function createEvaluatedTalent(
        TalentApplicationStatusEnum $status = TalentApplicationStatusEnum::ACCEPTED,
    ): array {
        $user = $this->createTalentUser('evaluated-talent@example.test');
        $talent = Talent::query()->create(['user_id' => $user->id]);
        $application = TalentApplication::query()->create([
            'talent_id' => $talent->id,
            'status' => $status,
            'submitted_at' => now(),
            'submission_snapshot' => [],
            'profile_completion_at_submission' => 100,
            'snapshot_version' => 1,
            'snapshot_captured_at' => now(),
            'reapply_at' => $status === TalentApplicationStatusEnum::REJECTED
                ? now()->addMonths(6)
                : null,
        ]);
        $adminUser = User::query()->create([
            'first_name' => 'Review',
            'last_name' => 'Admin',
            'email' => 'evaluation-admin@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::ADMIN,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $admin = Admin::query()->create(['user_id' => $adminUser->id]);

        TalentEvaluation::query()->create([
            'application_id' => $application->id,
            'evaluator_admin_id' => $admin->id,
            'technical_skills_rating' => 4,
            'communication_skills_rating' => 4,
            'problem_solving_rating' => 5,
            'soft_skills_rating' => 4,
            'hr_report' => 'Clear communicator.',
            'technical_report' => 'Strong technical fundamentals.',
            'psychology_report' => 'Calm under pressure.',
        ]);

        return [$user, $talent, $application];
    }

    private function createTalentUser(string $email): User
    {
        return User::query()->create([
            'first_name' => 'Talent',
            'last_name' => 'Person',
            'email' => $email,
            'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function recordPaidEvaluation(User $user, Talent $talent, TalentApplication $application): void
    {
        $service = $application->status === TalentApplicationStatusEnum::REJECTED
            ? PaidServiceEnum::DETAILED_REJECTION_FEEDBACK
            : PaidServiceEnum::PROFILE_EXPERT_REVIEW;
        Payment::query()->create([
            'reference' => (string) Str::uuid(),
            'purchase_key' => hash('sha256', 'evaluation-'.$application->id),
            'payer_user_id' => $user->id,
            'talent_id' => $talent->id,
            'talent_application_id' => $application->id,
            'service' => $service,
            'amount' => $service === PaidServiceEnum::DETAILED_REJECTION_FEEDBACK ? '100.0000' : '10.0000',
            'currency' => $service === PaidServiceEnum::DETAILED_REJECTION_FEEDBACK ? 'EGP' : 'USD',
            'status' => PaymentStatusEnum::PAID,
            'paid_at' => now(),
        ]);
    }
}
