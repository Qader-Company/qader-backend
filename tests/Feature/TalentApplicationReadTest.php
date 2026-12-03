<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiKey;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TalentApplicationReadTest extends TestCase
{
    use RefreshDatabase;

    public function test_application_response_includes_the_localized_screen_message(): void
    {
        $this->withoutMiddleware(CheckApiKey::class);
        $user = User::query()->create([
            'first_name' => 'Screen',
            'last_name' => 'Message',
            'email' => 'screen-message@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $talent = Talent::query()->create(['user_id' => $user->id]);
        TalentApplication::query()->create([
            'talent_id' => $talent->id,
            'status' => TalentApplicationStatusEnum::SUBMITTED,
            'submitted_at' => now(),
            'submission_snapshot' => ['user' => ['email' => $user->email]],
            'profile_completion_at_submission' => 100,
            'snapshot_version' => 1,
            'snapshot_captured_at' => now(),
        ]);
        Sanctum::actingAs($user, ['access', 'talent']);

        $this->withHeader('Accept-Language', 'ar')
            ->getJson('/api/v1/talent/application')
            ->assertOk()
            ->assertJsonPath('data.screen_state', 'under_review')
            ->assertJsonPath('data.status_message.key', 'under_review')
            ->assertJsonPath('data.status_message.type', 'info')
            ->assertJsonPath('data.status_message.title', 'ملفك قيد المراجعة');

        $this->withHeader('Accept-Language', 'ar')
            ->getJson('/api/v1/talent/onboarding/application')
            ->assertOk()
            ->assertJsonPath('data.screen_state', 'under_review')
            ->assertJsonPath('data.status_message.key', 'under_review')
            ->assertJsonPath('data.status_message.type', 'info')
            ->assertJsonPath('data.status_message.title', 'ملفك قيد المراجعة');
    }

    public function test_verified_talent_without_an_application_receives_not_found_instead_of_forbidden(): void
    {
        $this->withoutMiddleware(CheckApiKey::class);
        $user = User::query()->create([
            'first_name' => 'New',
            'last_name' => 'Talent',
            'email' => 'new-talent@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        Talent::query()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user, ['access', 'talent']);

        $this->getJson('/api/v1/talent/application')
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', __('talents.application.not_submitted'));
    }
}
