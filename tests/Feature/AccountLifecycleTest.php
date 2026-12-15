<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiKey;
use App\Modules\V1\Clients\Domain\Models\Client;
use App\Modules\V1\Countries\Domain\Models\Country;
use App\Modules\V1\Currencies\Domain\Models\Currency;
use App\Modules\V1\HiringRequests\Domain\Models\HiringOffer;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequest;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestItem;
use App\Modules\V1\JobTitles\Domain\Models\JobTitle;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Trash\Application\Services\TrashService;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use App\Modules\V1\Workspaces\Domain\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(CheckApiKey::class);
    }

    public function test_talent_can_delete_and_restore_an_eligible_account_with_otp(): void
    {
        Mail::fake();
        [$user, $talent] = $this->talent('restorable-talent@example.test');
        Sanctum::actingAs($user, ['access', 'talent']);

        $this->getJson('/api/v1/talent/account/deletion-eligibility')
            ->assertOk()
            ->assertJsonPath('data.can_delete', true)
            ->assertJsonPath('data.retention_days', 30)
            ->assertJsonCount(0, 'data.blockers');

        $this->deleteJson('/api/v1/talent/account', ['confirmation' => true])
            ->assertOk()
            ->assertJsonPath('data.retention_days', 30);

        $this->assertSoftDeleted('talents', ['id' => $talent->id]);
        $this->assertFalse($user->refresh()->is_active);
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/auth/talent/login', [
            'email' => $user->email,
            'password' => 'Password123!',
        ])->assertStatus(423)
            ->assertJsonPath('data.code', 'account_pending_deletion');

        $this->postJson('/api/v1/auth/talent/account-restoration/send-otp', [
            'email' => $user->email,
        ])->assertOk();

        $this->postJson('/api/v1/auth/talent/account-restoration', [
            'email' => $user->email,
            'otp' => '123456',
        ])->assertOk()
            ->assertJsonPath('data.restored', true);

        $this->assertDatabaseHas('talents', ['id' => $talent->id, 'deleted_at' => null]);
        $this->assertTrue($user->refresh()->is_active);
    }

    public function test_completed_hiring_request_with_accepted_offer_blocks_talent_deletion(): void
    {
        [$talentUser, $talent] = $this->talent('hired-talent@example.test');
        [$client, $workspace, $member] = $this->workspace();
        $jobTitle = JobTitle::query()->create(['name' => 'Backend Developer', 'is_active' => true]);
        $currency = Currency::query()->create([
            'code' => 'USD',
            'symbol' => '$',
            'is_active' => true,
            'en' => ['name' => 'US Dollar'],
            'ar' => ['name' => 'دولار أمريكي'],
        ]);
        $request = HiringRequest::query()->create([
            'workspace_id' => $workspace->id,
            'created_by_member_id' => $member->id,
            'status' => 'completed',
        ]);
        $item = HiringRequestItem::query()->create([
            'hiring_request_id' => $request->id,
            'talent_id' => $talent->id,
            'job_title_id' => $jobTitle->id,
            'contract_type' => 'managed',
            'interview_required' => false,
            'status' => 'completed',
        ]);
        HiringOffer::query()->create([
            'request_item_id' => $item->id,
            'salary_amount' => 1000,
            'currency_id' => $currency->id,
            'work_type' => 'full_time',
            'work_mode' => 'remote',
            'work_start_day' => 'sunday',
            'work_end_day' => 'thursday',
            'work_hours' => 8,
            'status' => 'accepted',
        ]);
        Sanctum::actingAs($talentUser, ['access', 'talent']);

        $this->getJson('/api/v1/talent/account/deletion-eligibility')
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.blockers.0', __('auth.account_deletion_blocked_by_completed_hiring'));

        $this->deleteJson('/api/v1/talent/account', ['confirmation' => true])
            ->assertConflict();

        $this->assertDatabaseHas('talents', ['id' => $talent->id, 'deleted_at' => null]);
        $this->assertNotNull($client);
    }

    public function test_empty_client_account_can_be_deleted_and_restored(): void
    {
        Mail::fake();
        $user = User::query()->create([
            'first_name' => 'Empty',
            'last_name' => 'Client',
            'email' => 'restorable-client@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::CLIENT,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $client = Client::query()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user, ['access', 'client']);

        $this->deleteJson('/api/v1/client/account', ['confirmation' => true])->assertOk();
        $this->assertSoftDeleted('clients', ['id' => $client->id]);
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/auth/client/account-restoration/send-otp', [
            'email' => $user->email,
        ])->assertOk();
        $this->postJson('/api/v1/auth/client/account-restoration', [
            'email' => $user->email,
            'otp' => '123456',
        ])->assertOk();

        $this->assertDatabaseHas('clients', ['id' => $client->id, 'deleted_at' => null]);
        $this->assertTrue($user->refresh()->is_active);
    }

    public function test_expired_self_deleted_talent_is_removed_from_trash_without_deleting_history(): void
    {
        [$user, $talent] = $this->talent('expired-self-delete@example.test');
        $application = TalentApplication::query()->create([
            'talent_id' => $talent->id,
            'status' => 'under_review',
            'submitted_at' => now(),
            'profile_completion_at_submission' => 100,
        ]);
        Sanctum::actingAs($user, ['access', 'talent']);
        $this->deleteJson('/api/v1/talent/account', ['confirmation' => true])->assertOk();
        Talent::withTrashed()->whereKey($talent->id)->update(['deleted_at' => now()->subDays(31)]);

        $this->assertSame(1, app(TrashService::class)->removeExpired());

        $stored = Talent::withTrashed()->findOrFail($talent->id);
        $this->assertNotNull($stored->removed_from_trash_at);
        $this->assertDatabaseHas('talent_applications', [
            'id' => $application->id,
            'talent_id' => $talent->id,
        ]);
        $this->assertNotSame('expired-self-delete@example.test', $user->refresh()->email);
    }

    public function test_client_cannot_delete_account_while_it_has_a_workspace_membership(): void
    {
        [$client, $workspace] = $this->workspace();
        $user = $client->user;
        Sanctum::actingAs($user, ['access', 'client']);

        $this->getJson('/api/v1/client/account/deletion-eligibility')
            ->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.blockers.0', __('auth.account_deletion_blocked_by_owned_workspaces'));

        $this->deleteJson('/api/v1/client/account', ['confirmation' => true])
            ->assertConflict();

        $this->assertDatabaseHas('clients', ['id' => $client->id, 'deleted_at' => null]);
        $this->assertNotNull($workspace);
    }

    /** @return array{User, Talent} */
    private function talent(string $email): array
    {
        $user = User::query()->create([
            'first_name' => 'Test',
            'last_name' => 'Talent',
            'email' => $email,
            'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        return [$user, Talent::query()->create(['user_id' => $user->id])];
    }

    /** @return array{Client, Workspace, WorkspaceMember} */
    private function workspace(): array
    {
        $user = User::query()->create([
            'first_name' => 'Test',
            'last_name' => 'Client',
            'email' => fake()->unique()->safeEmail(),
            'password' => 'Password123!',
            'type' => PortalTypeEnum::CLIENT,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $client = Client::query()->create(['user_id' => $user->id]);
        $country = Country::query()->create([
            'code' => fake()->unique()->lexify('??'),
            'is_active' => true,
            'en' => ['name' => 'Country'],
            'ar' => ['name' => 'دولة'],
        ]);
        $workspace = Workspace::query()->create([
            'owner_client_id' => $client->id,
            'name' => 'Test Workspace',
            'description' => 'Test workspace.',
            'is_company' => false,
            'country_id' => $country->id,
            'size_band' => '1-10',
        ]);
        $member = WorkspaceMember::query()->create([
            'workspace_id' => $workspace->id,
            'client_id' => $client->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        return [$client->load('user'), $workspace, $member];
    }
}
