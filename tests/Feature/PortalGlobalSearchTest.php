<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiKey;
use App\Modules\V1\AccessControl\Domain\Models\WorkspaceRole;
use App\Modules\V1\Clients\Domain\Models\Client;
use App\Modules\V1\Countries\Domain\Models\Country;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequest;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestItem;
use App\Modules\V1\JobTitles\Domain\Models\JobTitle;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use App\Modules\V1\Workspaces\Domain\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PortalGlobalSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(CheckApiKey::class);
    }

    public function test_client_search_is_workspace_scoped_and_keeps_talent_identity_private(): void
    {
        [$clientUser, $workspace, $member] = $this->clientWorkspace('Acme Technology');
        $jobTitle = JobTitle::query()->create(['name' => 'Backend Developer', 'is_active' => true]);
        $talent = $this->acceptedTalent('private-talent@example.test', $jobTitle);
        $request = $this->hiringRequest($workspace, $member, $talent, $jobTitle, 'HR-BACKEND');

        Sanctum::actingAs($clientUser, ['access', 'client']);

        $response = $this->getJson("/api/v1/client/workspaces/{$workspace->id}/search?q=Backend");

        $response->assertOk()
            ->assertJsonPath('data.query', 'Backend')
            ->assertJsonPath('data.requests.0.id', $request->id)
            ->assertJsonPath('data.talents.0.id', $talent->id)
            ->assertJsonPath('data.talents.0.job_title.name', 'Backend Developer');
        $this->assertStringNotContainsString('private-talent@example.test', $response->getContent());
    }

    public function test_talent_search_returns_only_own_requests_and_related_companies(): void
    {
        [, $workspace, $member] = $this->clientWorkspace('Acme Technology');
        $jobTitle = JobTitle::query()->create(['name' => 'Backend Developer', 'is_active' => true]);
        $talent = $this->acceptedTalent('search-talent@example.test', $jobTitle);
        $item = $this->hiringRequest($workspace, $member, $talent, $jobTitle, 'HR-ACME')->items()->firstOrFail();

        Sanctum::actingAs($talent->user, ['access', 'talent']);

        $this->getJson('/api/v1/talent/search?q=Acme')
            ->assertOk()
            ->assertJsonPath('data.query', 'Acme')
            ->assertJsonPath('data.requests.0.id', $item->id)
            ->assertJsonPath('data.companies.0.id', $workspace->id)
            ->assertJsonCount(0, 'data.talents');
    }

    /** @return array{User, Workspace, WorkspaceMember} */
    private function clientWorkspace(string $name): array
    {
        $country = Country::query()->firstOrCreate(
            ['code' => 'EG'],
            ['is_active' => true, 'en' => ['name' => 'Egypt'], 'ar' => ['name' => 'مصر']],
        );
        $user = $this->user('client-'.strtolower(str_replace(' ', '-', $name)).'@example.test', PortalTypeEnum::CLIENT);
        $client = Client::query()->create(['user_id' => $user->id]);
        $workspace = Workspace::query()->create([
            'owner_client_id' => $client->id,
            'name' => $name,
            'description' => 'Workspace used to verify portal search.',
            'is_company' => true,
            'country_id' => $country->id,
            'size_band' => '11-50',
        ]);
        $member = WorkspaceMember::query()->create([
            'workspace_id' => $workspace->id,
            'client_id' => $client->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $role = WorkspaceRole::query()->create([
            'workspace_id' => $workspace->id,
            'key' => 'owner',
            'name_en' => 'Owner',
            'name_ar' => 'المالك',
            'is_active' => true,
        ]);
        $member->roles()->attach($role);

        return [$user->load('client'), $workspace, $member];
    }

    private function acceptedTalent(string $email, JobTitle $jobTitle): Talent
    {
        $user = $this->user($email, PortalTypeEnum::TALENT);
        $talent = Talent::query()->create([
            'user_id' => $user->id,
            'job_title_id' => $jobTitle->id,
            'years_of_experience' => 5,
            'is_profile_active' => true,
        ]);
        TalentApplication::query()->create([
            'talent_id' => $talent->id,
            'status' => 'accepted',
            'submitted_at' => now(),
            'review_decided_at' => now(),
        ]);

        return $talent->load('user');
    }

    private function hiringRequest(
        Workspace $workspace,
        WorkspaceMember $member,
        Talent $talent,
        JobTitle $jobTitle,
        string $reference,
    ): HiringRequest {
        $request = HiringRequest::query()->create([
            'workspace_id' => $workspace->id,
            'reference' => $reference,
            'created_by_member_id' => $member->id,
            'status' => 'active',
            'submitted_at' => now(),
        ]);
        HiringRequestItem::query()->create([
            'hiring_request_id' => $request->id,
            'talent_id' => $talent->id,
            'reference' => 'RI-'.$reference,
            'job_title_id' => $jobTitle->id,
            'contract_type' => 'managed',
            'interview_required' => true,
            'status' => 'offer',
        ]);

        return $request;
    }

    private function user(string $email, PortalTypeEnum $type): User
    {
        return User::query()->create([
            'first_name' => 'Search',
            'last_name' => 'User',
            'email' => $email,
            'password' => 'Password123!',
            'type' => $type,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }
}
