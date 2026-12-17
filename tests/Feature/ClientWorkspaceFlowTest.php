<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiKey;
use App\Modules\V1\AccessControl\Application\Services\WorkspaceRoleService;
use App\Modules\V1\AccessControl\Domain\Models\WorkspaceRole;
use App\Modules\V1\Cities\Domain\Models\City;
use App\Modules\V1\Clients\Domain\Models\Client;
use App\Modules\V1\Countries\Domain\Models\Country;
use App\Modules\V1\Industries\Domain\Models\Industry;
use App\Modules\V1\ProfessionalFields\Domain\Models\ProfessionalField;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use App\Modules\V1\Workspaces\Application\Mail\WorkspaceMemberAccountMail;
use App\Modules\V1\Workspaces\Application\Services\WorkspaceService;
use App\Modules\V1\Workspaces\Application\Services\WorkspaceTeamService;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use App\Modules\V1\Workspaces\Domain\Models\WorkspaceMember;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientWorkspaceFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_creates_workspace_and_adds_member_with_multiple_roles(): void
    {
        Mail::fake();
        $this->seed(PermissionSeeder::class);
        $industry = Industry::query()->create(['slug' => 'technology', 'is_active' => true, 'en' => ['name' => 'Technology'], 'ar' => ['name' => 'التكنولوجيا']]);
        $secondIndustry = Industry::query()->create(['slug' => 'financial-services', 'is_active' => true, 'en' => ['name' => 'Financial Services'], 'ar' => ['name' => 'الخدمات المالية']]);
        $professionalField = ProfessionalField::query()->create(['is_active' => true, 'en' => ['name' => 'Software Development'], 'ar' => ['name' => 'تطوير البرمجيات']]);
        $secondProfessionalField = ProfessionalField::query()->create(['is_active' => true, 'en' => ['name' => 'Design'], 'ar' => ['name' => 'التصميم']]);
        $country = Country::query()->create(['code' => 'EG', 'is_active' => true, 'en' => ['name' => 'Egypt'], 'ar' => ['name' => 'مصر']]);
        $city = City::query()->create(['country_id' => $country->id, 'is_active' => true, 'en' => ['name' => 'Cairo'], 'ar' => ['name' => 'القاهرة']]);
        $owner = $this->clientUser('owner@example.test');
        $workspaceService = app(WorkspaceService::class);
        $workspace = $workspaceService->create($owner, ['name' => 'Qader Client', 'industry_ids' => [$industry->id, $secondIndustry->id], 'professional_field_ids' => [$professionalField->id, $secondProfessionalField->id], 'description' => 'Workspace description', 'is_company' => true, 'country_id' => $country->id, 'city_id' => $city->id, 'size_band' => '11-50', 'website_url' => 'https://example.com', 'social_links' => [['platform' => 'linkedin', 'url' => 'https://linkedin.com/company/example']]]);
        $otherCountry = Country::query()->create(['code' => 'SA', 'is_active' => true, 'en' => ['name' => 'Saudi Arabia'], 'ar' => ['name' => 'السعودية']]);
        $workspace = $workspaceService->update($owner, $workspace, ['country_id' => $otherCountry->id]);
        $this->assertNull($workspace->city_id);
        $this->assertEqualsCanonicalizing([$industry->id, $secondIndustry->id], $workspace->industries->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$professionalField->id, $secondProfessionalField->id], $workspace->professionalFields->pluck('id')->all());
        $roles = app(WorkspaceRoleService::class);
        $manager = $roles->createRole($owner, $workspace, ['name_en' => 'Manager', 'name_ar' => 'مدير', 'permissions' => ['client.members.view', 'client.members.create']]);
        $viewer = $roles->createRole($owner, $workspace, ['name_en' => 'Viewer', 'name_ar' => 'مشاهد', 'permissions' => ['client.workspace.view']]);
        $team = app(WorkspaceTeamService::class);
        $member = $team->createMember($owner, $workspace, ['first_name' => 'Team', 'last_name' => 'Member', 'email' => 'member@example.test', 'role_ids' => [$manager->id, $viewer->id]]);
        Mail::assertQueued(WorkspaceMemberAccountMail::class, fn (WorkspaceMemberAccountMail $mail) => $mail->email === 'member@example.test' && $mail->temporaryPassword !== null && ! $mail->existingAccount);
        $this->assertCount(2, $member->roles);
        $this->assertSame('active', $member->status->value);
        $this->assertTrue($member->client->user->must_change_password);
        $this->assertDatabaseHas('workspace_members', ['workspace_id' => $workspace->id, 'client_id' => $member->client_id, 'deleted_at' => null]);
        $this->assertSame([$member->id], $team->members($owner, $workspace, ['search' => 'member@example.test'])->pluck('id')->all());
        $this->assertSame([], $team->members($owner, $workspace, ['status' => 'suspended'])->pluck('id')->all());
        $this->assertSame([$member->id], $team->members($owner, $workspace, ['role_id' => $manager->id])->pluck('id')->all());
        $this->assertSame([$manager->id], $roles->roles($owner, $workspace, ['search' => 'Manager'])->pluck('id')->all());
        $this->assertFalse($roles->roles($owner, $workspace, ['is_active' => false])->contains('id', $manager->id));

        $outsider = $this->clientUser('outsider@example.test');
        $this->expectException(ModelNotFoundException::class);
        $workspaceService->show($outsider, $workspace);
    }

    public function test_member_and_role_ids_cannot_cross_workspace_boundaries(): void
    {
        $this->withoutMiddleware(CheckApiKey::class);
        $this->seed(PermissionSeeder::class);
        $country = Country::query()->create([
            'code' => 'EG', 'is_active' => true,
            'en' => ['name' => 'Egypt'], 'ar' => ['name' => 'مصر'],
        ]);
        $owner = $this->clientUser('boundary-owner@example.test');
        $firstWorkspace = $this->workspace($owner, $country, 'First Boundary Workspace');
        $secondWorkspace = $this->workspace($owner, $country, 'Second Boundary Workspace');
        $targetRole = WorkspaceRole::query()->create([
            'workspace_id' => $secondWorkspace->id,
            'key' => 'target_role',
            'name_en' => 'Target Role',
            'name_ar' => 'الدور المستهدف',
            'is_active' => true,
        ]);
        $targetUser = $this->clientUser('boundary-member@example.test');
        $targetMember = WorkspaceMember::query()->create([
            'workspace_id' => $secondWorkspace->id,
            'client_id' => $targetUser->client->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $targetMember->roles()->attach($targetRole);
        Sanctum::actingAs($owner, ['access', 'client']);

        $memberUrl = "/api/v1/client/workspaces/{$firstWorkspace->id}/members/{$targetMember->id}";
        $this->getJson($memberUrl)->assertNotFound();
        $this->patchJson($memberUrl, ['status' => 'suspended'])->assertNotFound();
        $this->deleteJson($memberUrl)->assertNotFound();

        $roleUrl = "/api/v1/client/workspaces/{$firstWorkspace->id}/roles/{$targetRole->id}";
        $this->getJson($roleUrl)->assertNotFound();
        $this->patchJson($roleUrl, ['name_en' => 'Cross Workspace Rename'])->assertNotFound();
        $this->patchJson($roleUrl.'/status', ['is_active' => false])->assertNotFound();
        $this->deleteJson($roleUrl)->assertNotFound();

        $this->assertDatabaseHas('workspace_members', [
            'id' => $targetMember->id,
            'workspace_id' => $secondWorkspace->id,
            'status' => 'active',
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('workspace_roles', [
            'id' => $targetRole->id,
            'workspace_id' => $secondWorkspace->id,
            'name_en' => 'Target Role',
            'is_active' => true,
            'deleted_at' => null,
        ]);
    }

    private function workspace(User $owner, Country $country, string $name): Workspace
    {
        $workspace = Workspace::query()->create([
            'owner_client_id' => $owner->client->id,
            'name' => $name,
            'description' => 'Authorization boundary workspace.',
            'is_company' => false,
            'country_id' => $country->id,
            'size_band' => '1-10',
        ]);
        $member = WorkspaceMember::query()->create([
            'workspace_id' => $workspace->id,
            'client_id' => $owner->client->id,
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

        return $workspace;
    }

    private function clientUser(string $email): User
    {
        $user = User::query()->create(['first_name' => 'Owner', 'last_name' => 'Client', 'email' => $email, 'password' => 'Password123!', 'type' => PortalTypeEnum::CLIENT, 'is_active' => true, 'email_verified_at' => now()]);
        Client::query()->create(['user_id' => $user->id]);

        return $user->load('client');
    }
}
