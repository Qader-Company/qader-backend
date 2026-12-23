<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiKey;
use App\Modules\V1\AccessControl\Domain\Models\WorkspaceRole;
use App\Modules\V1\Admins\Domain\Models\Admin;
use App\Modules\V1\Clients\Domain\Models\Client;
use App\Modules\V1\ContractTypes\Domain\Models\ContractType;
use App\Modules\V1\Countries\Domain\Models\Country;
use App\Modules\V1\Currencies\Application\Services\DisplayExchangeRateSyncService;
use App\Modules\V1\Currencies\Domain\Models\Currency;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequest;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestItemStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestStatusEnum;
use App\Modules\V1\JobTitles\Domain\Models\JobTitle;
use App\Modules\V1\Payments\Domain\Models\Payment;
use App\Modules\V1\Payments\Domain\ValueObjects\PaidServiceEnum;
use App\Modules\V1\Payments\Domain\ValueObjects\PaymentStatusEnum;
use App\Modules\V1\ProfessionalFields\Domain\Models\ProfessionalField;
use App\Modules\V1\Skills\Domain\Models\Skill;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\Models\TalentBlacklistEntry;
use App\Modules\V1\TalentApplications\Domain\Models\TalentEvaluation;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\TalentMarketplace\Application\Services\TalentExpertOpinionAccessService;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Talents\Domain\ValueObjects\SeniorityLevelEnum;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use App\Modules\V1\Workspaces\Domain\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientTalentMarketplaceFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Workspace $workspace;

    private ProfessionalField $field;

    private JobTitle $jobTitle;

    private Skill $skill;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(CheckApiKey::class);
        $country = Country::query()->create([
            'code' => 'EG',
            'is_active' => true,
            'en' => ['name' => 'Egypt'],
            'ar' => ['name' => 'مصر'],
        ]);
        $this->field = ProfessionalField::query()->create([
            'is_active' => true,
            'en' => ['name' => 'Software Development'],
            'ar' => ['name' => 'تطوير البرمجيات'],
        ]);
        $this->jobTitle = JobTitle::query()->create([
            'name' => 'Backend Developer',
            'is_active' => true,
        ]);
        $this->skill = Skill::query()->create([
            'name' => 'Laravel',
            'is_active' => true,
        ]);
        ContractType::query()->where('type', 'managed')->update([
            'is_active' => true,
            'fee_type' => 'percentage',
            'percentage' => 10,
            'work_start_day' => 'sunday',
            'work_end_day' => 'thursday',
            'work_start_time' => '09:00',
            'work_end_time' => '17:00',
            'work_type' => 'full_time',
            'work_mode' => 'remote',
        ]);

        $this->owner = $this->clientUser('owner@example.test');
        $this->workspace = Workspace::query()->create([
            'owner_client_id' => $this->owner->client->id,
            'name' => 'Owner Workspace',
            'description' => 'Workspace used for marketplace tests.',
            'is_company' => true,
            'country_id' => $country->id,
            'size_band' => '11-50',
        ]);
        $this->workspace->professionalFields()->attach($this->field);

        $member = WorkspaceMember::query()->create([
            'workspace_id' => $this->workspace->id,
            'client_id' => $this->owner->client->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $role = WorkspaceRole::query()->create([
            'workspace_id' => $this->workspace->id,
            'key' => 'owner',
            'name_en' => 'Owner',
            'name_ar' => 'المالك',
            'is_active' => true,
        ]);
        $member->roles()->attach($role);

        Sanctum::actingAs($this->owner, ['access', 'client']);
    }

    public function test_marketplace_only_returns_eligible_anonymous_talents(): void
    {
        $accepted = $this->talent('accepted@example.test', true, true);
        $this->talent('rejected@example.test', false, true);
        $this->talent('inactive@example.test', true, false);
        $blacklisted = $this->talent('blacklisted@example.test', true, true);
        $this->blacklist($blacklisted);

        $response = $this->getJson($this->marketplaceUrl());

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $accepted->id)
            ->assertJsonPath('data.data.0.talent_code', $accepted->talent_code)
            ->assertJsonPath('data.data.0.job_title.name', 'Backend Developer')
            ->assertJsonPath('data.data.0.top_skills.0.name', 'Laravel')
            ->assertJsonPath('data.data.0.is_selected', false)
            ->assertJsonPath('data.data.0.available_actions.0', 'view_profile')
            ->assertJsonPath('data.data.0.available_actions.1', 'add_to_squad');

        $this->assertStringNotContainsString('accepted@example.test', $response->getContent());
        $this->assertStringNotContainsString('PrivateAccepted', $response->getContent());

        $details = $this->getJson($this->marketplaceUrl('/'.$accepted->id));
        $details->assertOk()
            ->assertJsonPath('data.id', $accepted->id)
            ->assertJsonPath('data.expert_opinion_is_available', false)
            ->assertJsonMissingPath('data.expert_opinion')
            ->assertJsonMissingPath('data.email')
            ->assertJsonMissingPath('data.first_name')
            ->assertJsonMissingPath('data.phone_number')
            ->assertJsonMissingPath('data.cv');
    }

    public function test_marketplace_excludes_talents_in_pending_active_or_completed_hiring_requests(): void
    {
        $pending = $this->talent('pending-hiring@example.test', true, true);
        $active = $this->talent('active-hiring@example.test', true, true);
        $completed = $this->talent('completed-hiring@example.test', true, true);
        $cancelled = $this->talent('cancelled-hiring@example.test', true, true);
        $available = $this->talent('available-hiring@example.test', true, true);
        $memberId = WorkspaceMember::query()->where('workspace_id', $this->workspace->id)->value('id');

        foreach ([
            [$pending, HiringRequestStatusEnum::PENDING, HiringRequestItemStatusEnum::PENDING],
            [$active, HiringRequestStatusEnum::ACTIVE, HiringRequestItemStatusEnum::OFFER],
            [$completed, HiringRequestStatusEnum::COMPLETED, HiringRequestItemStatusEnum::COMPLETED],
            [$cancelled, HiringRequestStatusEnum::CANCELLED, HiringRequestItemStatusEnum::CANCELLED],
        ] as [$talent, $requestStatus, $itemStatus]) {
            $request = HiringRequest::query()->create([
                'workspace_id' => $this->workspace->id,
                'created_by_member_id' => $memberId,
                'status' => $requestStatus,
            ]);
            $request->items()->create([
                'talent_id' => $talent->id,
                'job_title_id' => $talent->job_title_id,
                'contract_type' => 'managed',
                'interview_required' => true,
                'status' => $itemStatus,
            ]);
        }

        $ids = $this->getJson($this->marketplaceUrl())
            ->assertOk()
            ->json('data.data.*.id');

        $this->assertNotContains($pending->id, $ids);
        $this->assertNotContains($active->id, $ids);
        $this->assertNotContains($completed->id, $ids);
        $this->assertContains($cancelled->id, $ids);
        $this->assertContains($available->id, $ids);

        $this->mock(TalentExpertOpinionAccessService::class)
            ->shouldReceive('isAvailable')
            ->once()
            ->andReturn(false);
        foreach ([
            'qader_expert_opinion_price' => 250.0,
            'qader_expert_opinion_currency' => 'EGP',
            'detailed_rejection_feedback_price' => 100.0,
            'detailed_rejection_feedback_currency' => 'EGP',
            'detailed_rejection_feedback_skips_reapply_waiting_period' => false,
            'profile_expert_review_price' => 10.0,
            'profile_expert_review_currency' => 'USD',
        ] as $name => $value) {
            DB::table('settings')->updateOrInsert(
                ['group' => 'paid_services', 'name' => $name],
                ['payload' => json_encode($value), 'locked' => false],
            );
        }
        $this->getJson($this->marketplaceUrl('/'.$active->id))
            ->assertOk()
            ->assertJsonPath('data.id', $active->id);
    }

    public function test_deactivated_talent_profile_is_hidden_from_marketplace(): void
    {
        $talent = $this->talent('deactivated-profile@example.test', true, true);
        $talent->update(['is_profile_active' => false]);

        $this->getJson($this->marketplaceUrl())
            ->assertOk()
            ->assertJsonCount(0, 'data.data');

        $this->getJson($this->marketplaceUrl('/'.$talent->id))
            ->assertNotFound();

        $talent->update(['is_profile_active' => true]);

        $this->getJson($this->marketplaceUrl())
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
    }

    public function test_client_can_open_an_available_expert_opinion_after_payment(): void
    {
        $talent = $this->talent('expert-opinion@example.test', true, true);
        $application = TalentApplication::query()
            ->where('talent_id', $talent->id)
            ->firstOrFail();
        $adminUser = User::query()->create([
            'first_name' => 'Expert',
            'last_name' => 'Reviewer',
            'email' => 'expert-reviewer@example.test',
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
            'communication_skills_rating' => 5,
            'problem_solving_rating' => 4,
            'soft_skills_rating' => 5,
            'hr_report' => 'Strong leadership and collaboration.',
            'technical_report' => 'Advanced technical proficiency.',
            'psychology_report' => 'Adaptable and calm under pressure.',
        ]);

        $this->getJson($this->marketplaceUrl('/'.$talent->id))
            ->assertOk()
            ->assertJsonPath('data.expert_opinion_is_available', false);

        Payment::query()->create([
            'reference' => (string) Str::uuid(),
            'purchase_key' => hash('sha256', 'expert-opinion-'.$talent->id),
            'payer_user_id' => $this->owner->id,
            'owner_client_id' => $this->workspace->owner_client_id,
            'talent_id' => $talent->id,
            'service' => PaidServiceEnum::QADER_EXPERT_OPINION,
            'amount' => '250.0000',
            'currency' => 'EGP',
            'status' => PaymentStatusEnum::PAID,
            'paid_at' => now(),
        ]);

        $this->getJson($this->marketplaceUrl('/'.$talent->id))
            ->assertOk()
            ->assertJsonPath('data.expert_opinion_is_available', true);

        $this->getJson($this->marketplaceUrl('/'.$talent->id.'/expert-opinion'))
            ->assertOk()
            ->assertJsonPath('data.talent_code', $talent->talent_code)
            ->assertJsonPath('data.ratings.technical_skills', 4)
            ->assertJsonPath('data.average_rating', 4.5)
            ->assertJsonPath('data.reports.hr', 'Strong leadership and collaboration.')
            ->assertJsonPath('data.final_feedback', null)
            ->assertJsonPath('data.tips', []);
    }

    public function test_owner_can_build_a_workspace_scoped_squad_without_duplicates(): void
    {
        $talent = $this->talent('squad@example.test', true, true);

        $this->postJson($this->selectionUrl(), ['talent_id' => $talent->id])
            ->assertCreated()
            ->assertJsonPath('data.id', $talent->id)
            ->assertJsonPath('data.is_selected', true)
            ->assertJsonPath('data.available_actions.1', 'remove_from_squad');

        $this->postJson($this->selectionUrl(), ['talent_id' => $talent->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('talent_id');

        $this->getJson($this->selectionUrl())
            ->assertOk()
            ->assertJsonMissingPath('data.data')
            ->assertJsonCount(1, 'data.selections')
            ->assertJsonPath('data.selections.0.id', $talent->id)
            ->assertJsonPath('data.selections.0.notice_period_days', 30)
            ->assertJsonCount(1, 'data.contract_types')
            ->assertJsonPath('data.contract_types.0.type', 'managed')
            ->assertJsonPath('data.contract_types.0.name', 'Managed Contract')
            ->assertJsonPath('data.contract_types.0.defaults.work_hours', 8)
            ->assertJsonPath('data.contract_types.0.fee.fixed_amount', null)
            ->assertJsonPath('data.contract_types.0.fee.fixed_currency', null)
            ->assertJsonMissingPath('data.contract_types.0.fee.percentage')
            ->assertJsonMissingPath('data.contract_types.0.description')
            ->assertJsonMissingPath('data.contract_types.0.benefits')
            ->assertJsonMissingPath('data.contract_types.0.terms')
            ->assertJsonMissingPath('data.contract_types.0.fee_overrides');

        $this->getJson($this->selectionUrl(), ['Accept-Language' => 'ar'])
            ->assertOk()
            ->assertJsonPath('data.contract_types.0.name', 'عقد مُدار');

        $this->getJson($this->selectionUrl())
            ->assertOk()
            ->assertJsonPath('data.contract_types.0.name', 'Managed Contract');

        $this->getJson($this->selectionUrl(), ['X-Locale' => 'ar'])
            ->assertOk()
            ->assertJsonPath('data.contract_types.0.name', 'Managed Contract');

        $this->getJson('/api/v1/client/master-data/countries', [
            'Accept-Language' => 'fr-FR, ar-EG;q=0.9, en;q=0.8',
        ])
            ->assertOk()
            ->assertJsonPath('data.0.name', 'مصر');

        $this->getJson('/api/v1/client/master-data/countries')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Egypt');

        $this->deleteJson($this->selectionUrl('/'.$talent->id))
            ->assertOk();
        $this->assertDatabaseMissing('workspace_talent_selections', [
            'workspace_id' => $this->workspace->id,
            'talent_id' => $talent->id,
        ]);
    }

    public function test_salary_filters_require_currency_but_currency_can_be_used_alone(): void
    {
        $this->getJson($this->marketplaceUrl().'?salary_min=1000')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('currency_id');

        $this->getJson($this->marketplaceUrl().'?currency_id=999999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('currency_id')
            ->assertJsonMissingValidationErrors(['salary_min', 'salary_max']);
    }

    public function test_marketplace_can_add_a_cached_display_currency_without_changing_original_salary(): void
    {
        $usd = Currency::query()->create([
            'code' => 'USD',
            'symbol' => '$',
            'is_active' => true,
            'en' => ['name' => 'US Dollar'],
            'ar' => ['name' => 'الدولار الأمريكي'],
        ]);
        $sar = Currency::query()->create([
            'code' => 'SAR',
            'symbol' => 'ر.س',
            'is_active' => true,
            'en' => ['name' => 'Saudi Riyal'],
            'ar' => ['name' => 'الريال السعودي'],
        ]);
        $talent = $this->talent('converted-salary@example.test', true, true);
        $talent->update([
            'expected_salary_min' => 3000,
            'expected_salary_max' => 4500,
            'expected_currency_id' => $usd->id,
        ]);
        Cache::forever(DisplayExchangeRateSyncService::CACHE_KEY_PREFIX.'USD', [
            'base' => 'USD',
            'provider' => 'exchange_rate_api',
            'effective_at' => '2026-12-10T00:00:00Z',
            'fetched_at' => '2026-12-10T01:00:00Z',
            'rates' => ['USD' => 1, 'SAR' => 3.75],
        ]);

        $this->getJson($this->marketplaceUrl())
            ->assertOk()
            ->assertJsonPath('data.data.0.indicative_salary.minimum', 3000)
            ->assertJsonPath('data.data.0.indicative_salary.currency.code', 'USD')
            ->assertJsonPath('data.data.0.indicative_salary.display.minimum', 3000)
            ->assertJsonPath('data.data.0.indicative_salary.display.currency.code', 'USD');

        $this->getJson($this->marketplaceUrl('/filters'))
            ->assertOk()
            ->assertJsonPath('data.default_display_currency.code', 'USD');

        $this->getJson($this->marketplaceUrl().'?display_currency_id='.$sar->id)
            ->assertOk()
            ->assertJsonPath('data.data.0.indicative_salary.minimum', 3000)
            ->assertJsonPath('data.data.0.indicative_salary.currency.code', 'USD')
            ->assertJsonPath('data.data.0.indicative_salary.display.minimum', 11250)
            ->assertJsonPath('data.data.0.indicative_salary.display.maximum', 16875)
            ->assertJsonPath('data.data.0.indicative_salary.display.currency.code', 'SAR')
            ->assertJsonPath('data.data.0.indicative_salary.conversion_unavailable', false);

        $this->getJson($this->marketplaceUrl().'?display_currency_id=999999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('display_currency_id');
    }

    public function test_requested_display_conversion_falls_back_to_original_salary_when_rates_are_unavailable(): void
    {
        $usd = Currency::query()->create([
            'code' => 'USD',
            'symbol' => '$',
            'is_active' => true,
            'en' => ['name' => 'US Dollar'],
            'ar' => ['name' => 'الدولار الأمريكي'],
        ]);
        $sar = Currency::query()->create([
            'code' => 'SAR',
            'symbol' => 'ر.س',
            'is_active' => true,
            'en' => ['name' => 'Saudi Riyal'],
            'ar' => ['name' => 'الريال السعودي'],
        ]);
        $talent = $this->talent('unconverted-salary@example.test', true, true);
        $talent->update([
            'expected_salary_min' => 3000,
            'expected_salary_max' => 4500,
            'expected_currency_id' => $usd->id,
        ]);

        $this->getJson($this->marketplaceUrl().'?display_currency_id='.$sar->id)
            ->assertOk()
            ->assertJsonPath('data.data.0.indicative_salary.minimum', 3000)
            ->assertJsonPath('data.data.0.indicative_salary.display', null)
            ->assertJsonPath('data.data.0.indicative_salary.conversion_unavailable', true);
    }

    public function test_workspace_membership_is_not_leaked_to_outsiders(): void
    {
        $talent = $this->talent('private-opinion@example.test', true, true);
        $outsider = $this->clientUser('outsider@example.test');
        Sanctum::actingAs($outsider, ['access', 'client']);

        $this->getJson($this->marketplaceUrl())->assertNotFound();
        $this->getJson($this->marketplaceUrl('/'.$talent->id.'/expert-opinion'))->assertNotFound();
    }

    public function test_workspace_member_without_marketplace_permission_is_forbidden(): void
    {
        $talent = $this->talent('permission-protected@example.test', true, true);
        $memberUser = $this->clientUser('member-without-marketplace@example.test');
        $member = WorkspaceMember::query()->create([
            'workspace_id' => $this->workspace->id,
            'client_id' => $memberUser->client->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $role = WorkspaceRole::query()->create([
            'workspace_id' => $this->workspace->id,
            'key' => 'viewer',
            'name_en' => 'Viewer',
            'name_ar' => 'مشاهد',
            'is_active' => true,
        ]);
        $member->roles()->attach($role);
        Sanctum::actingAs($memberUser, ['access', 'client']);

        $this->getJson($this->marketplaceUrl())
            ->assertForbidden()
            ->assertJsonMissing(['talent_code' => $talent->talent_code]);
    }

    private function talent(string $email, bool $accepted, bool $active): Talent
    {
        $user = User::query()->create([
            'first_name' => 'PrivateAccepted',
            'last_name' => 'Talent',
            'email' => $email,
            'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT,
            'is_active' => $active,
            'email_verified_at' => now(),
        ]);
        $talent = Talent::query()->create([
            'user_id' => $user->id,
            'professional_field_id' => $this->field->id,
            'job_title_id' => $this->jobTitle->id,
            'seniority_level' => SeniorityLevelEnum::SENIOR,
            'years_of_experience' => 7,
            'professional_summary' => 'Experienced backend engineer.',
            'phone_country_code' => '+20',
            'phone_number' => '1000000000',
            'notice_period_days' => 30,
            'profile_completion_percentage' => 100,
            'onboarding_completed_at' => now(),
        ]);
        $talent->skills()->attach($this->skill);
        TalentApplication::query()->create([
            'talent_id' => $talent->id,
            'status' => $accepted
                ? TalentApplicationStatusEnum::ACCEPTED
                : TalentApplicationStatusEnum::REJECTED,
            'submitted_at' => now()->subDay(),
            'review_decided_at' => now(),
            'profile_completion_at_submission' => 100,
        ]);

        return $talent->refresh();
    }

    private function blacklist(Talent $talent): void
    {
        $adminUser = User::query()->create([
            'first_name' => 'Admin',
            'last_name' => 'User',
            'email' => 'blacklist-admin@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::ADMIN,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $admin = Admin::query()->create(['user_id' => $adminUser->id]);
        $application = TalentApplication::query()->where('talent_id', $talent->id)->firstOrFail();
        TalentBlacklistEntry::query()->create([
            'talent_id' => $talent->id,
            'application_id' => $application->id,
            'blacklist_reason' => 'Test blacklist entry.',
            'blocked_by_admin_id' => $admin->id,
            'blocked_at' => now(),
        ]);
    }

    private function clientUser(string $email): User
    {
        $user = User::query()->create([
            'first_name' => 'Client',
            'last_name' => 'User',
            'email' => $email,
            'password' => 'Password123!',
            'type' => PortalTypeEnum::CLIENT,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        Client::query()->create(['user_id' => $user->id]);

        return $user->load('client');
    }

    private function marketplaceUrl(string $suffix = ''): string
    {
        return "/api/v1/client/workspaces/{$this->workspace->id}/talent-marketplace{$suffix}";
    }

    private function selectionUrl(string $suffix = ''): string
    {
        return "/api/v1/client/workspaces/{$this->workspace->id}/talent-selections{$suffix}";
    }
}
