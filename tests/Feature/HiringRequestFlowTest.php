<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiKey;
use App\Modules\V1\AccessControl\Domain\Models\Role;
use App\Modules\V1\AccessControl\Domain\Models\WorkspaceRole;
use App\Modules\V1\Admins\Domain\Models\Admin;
use App\Modules\V1\Clients\Domain\Models\Client;
use App\Modules\V1\ContractTypes\Domain\Models\ContractType;
use App\Modules\V1\Countries\Domain\Models\Country;
use App\Modules\V1\Currencies\Application\Services\DisplayExchangeRateSyncService;
use App\Modules\V1\Currencies\Domain\Models\Currency;
use App\Modules\V1\HiringRequests\Application\Services\HiringOfferExpirationService;
use App\Modules\V1\HiringRequests\Domain\Models\HiringInterview;
use App\Modules\V1\HiringRequests\Domain\Models\HiringOffer;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequest;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestItem;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestItemStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestStatusEnum;
use App\Modules\V1\Industries\Domain\Models\Industry;
use App\Modules\V1\JobTitles\Domain\Models\JobTitle;
use App\Modules\V1\ProfessionalFields\Domain\Models\ProfessionalField;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use App\Modules\V1\Workspaces\Domain\Models\WorkspaceMember;
use App\Modules\V1\Workspaces\Domain\Models\WorkspaceTalentSelection;
use Database\Seeders\AdminRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HiringRequestFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Workspace $workspace;

    private WorkspaceMember $member;

    private Talent $talent;

    private Currency $currency;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(CheckApiKey::class);
        $this->seed([PermissionSeeder::class, AdminRoleSeeder::class]);
        foreach ([
            'offer_response_duration_hours' => 48,
            'post_interview_decision_duration_hours' => 24,
            'talent_offer_no_response_limit' => 2,
        ] as $name => $value) {
            DB::table('settings')->updateOrInsert(
                ['group' => 'hiring', 'name' => $name],
                ['payload' => json_encode($value), 'locked' => false],
            );
        }

        $country = Country::query()->create([
            'code' => 'EG', 'is_active' => true,
            'en' => ['name' => 'Egypt'], 'ar' => ['name' => 'مصر'],
        ]);
        $field = ProfessionalField::query()->create([
            'is_active' => true,
            'en' => ['name' => 'Software'], 'ar' => ['name' => 'برمجيات'],
        ]);
        $industry = Industry::query()->create([
            'slug' => 'technology',
            'is_active' => true,
            'en' => ['name' => 'Technology'], 'ar' => ['name' => 'التقنية'],
        ]);
        $jobTitle = JobTitle::query()->create(['name' => 'Backend Developer', 'is_active' => true]);
        $this->currency = Currency::query()->create([
            'code' => 'USD', 'symbol' => '$', 'is_active' => true,
            'en' => ['name' => 'US Dollar'], 'ar' => ['name' => 'دولار أمريكي'],
        ]);
        ContractType::query()->where('type', 'managed')->update([
            'is_active' => true,
            'fee_type' => 'fixed',
            'fixed_amount' => 500,
            'fixed_currency_id' => $this->currency->id,
            'percentage' => null,
            'work_start_day' => 'sunday',
            'work_end_day' => 'thursday',
            'work_start_time' => '09:00',
            'work_end_time' => '17:00',
            'work_type' => 'full_time',
            'work_mode' => 'remote',
        ]);

        $this->owner = $this->clientUser('owner-hiring@example.test');
        $this->workspace = Workspace::query()->create([
            'owner_client_id' => $this->owner->client->id,
            'name' => 'Hiring Workspace',
            'description' => 'Hiring request test workspace.',
            'is_company' => true,
            'country_id' => $country->id,
            'size_band' => '11-50',
            'website_url' => 'https://hiring-workspace.example.test',
        ]);
        $this->workspace->industries()->attach($industry);
        $this->member = WorkspaceMember::query()->create([
            'workspace_id' => $this->workspace->id,
            'client_id' => $this->owner->client->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $ownerRole = WorkspaceRole::query()->create([
            'workspace_id' => $this->workspace->id,
            'key' => 'owner',
            'name_en' => 'Owner',
            'name_ar' => 'المالك',
            'is_active' => true,
        ]);
        $this->member->roles()->attach($ownerRole);

        $talentUser = User::query()->create([
            'first_name' => 'Hidden', 'last_name' => 'Talent',
            'email' => 'hiring-talent@example.test', 'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT, 'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $this->talent = Talent::query()->create([
            'user_id' => $talentUser->id,
            'professional_field_id' => $field->id,
            'job_title_id' => $jobTitle->id,
            'notice_period_days' => 30,
            'expected_salary_min' => 5000,
            'expected_salary_max' => 7000,
            'expected_currency_id' => $this->currency->id,
        ]);
        TalentApplication::query()->create([
            'talent_id' => $this->talent->id,
            'status' => TalentApplicationStatusEnum::ACCEPTED,
            'submitted_at' => now()->subDay(),
            'review_decided_at' => now(),
            'profile_completion_at_submission' => 100,
        ]);
        $this->selectTalent();
        Sanctum::actingAs($this->owner, ['access', 'client']);
    }

    public function test_client_creates_and_submits_a_private_workspace_request(): void
    {
        $submitted = $this->postJson($this->clientUrl(), $this->draftBody())
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.progress', 0)
            ->assertJsonPath('data.items.0.offer.notice_period_days', 30)
            ->assertJsonPath('data.items.0.offer.work_hours', 8)
            ->assertJsonPath('data.items.0.contract_configuration.name', 'Managed Contract')
            ->assertJsonMissingPath('data.items.0.talent.full_name')
            ->json('data');

        $this->getJson($this->clientUrl("/{$submitted['id']}"), ['Accept-Language' => 'ar'])
            ->assertOk()
            ->assertJsonPath('data.items.0.contract_configuration.name', 'عقد مُدار');

        $this->assertDatabaseMissing('workspace_talent_selections', [
            'workspace_id' => $this->workspace->id,
            'talent_id' => $this->talent->id,
        ]);
        $this->assertDatabaseHas('hiring_request_events', [
            'hiring_request_id' => $submitted['id'],
            'action' => 'submitted',
        ]);
    }

    public function test_client_offer_is_stored_in_the_selected_marketplace_currency(): void
    {
        $sar = Currency::query()->create([
            'code' => 'SAR', 'symbol' => '﷼', 'is_active' => true,
            'en' => ['name' => 'Saudi Riyal'], 'ar' => ['name' => 'الريال السعودي'],
        ]);
        Cache::forever(DisplayExchangeRateSyncService::CACHE_KEY_PREFIX.'USD', [
            'base' => 'USD',
            'provider' => 'exchange_rate_api',
            'effective_at' => '2026-12-20T00:00:00Z',
            'fetched_at' => '2026-12-20T01:00:00Z',
            'rates' => ['USD' => 1, 'SAR' => 3.75],
        ]);
        $body = $this->draftBody();
        $body['items'][0]['salary_amount'] = 22500;
        $body['items'][0]['currency_id'] = $sar->id;

        $this->postJson($this->clientUrl(), $body)
            ->assertCreated()
            ->assertJsonPath('data.items.0.offer.salary_amount', '22500.0000')
            ->assertJsonPath('data.items.0.offer.currency.code', 'SAR');

        $this->assertDatabaseHas('hiring_offers', [
            'salary_amount' => 22500,
            'currency_id' => $sar->id,
        ]);
    }

    public function test_client_hiring_request_list_returns_progress_out_of_one_hundred(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $request = HiringRequest::query()->with('items')->findOrFail($requestId);
        $firstItem = $request->items->firstOrFail();
        $firstItem->update(['status' => HiringRequestItemStatusEnum::ACCEPTED]);

        $this->getJson($this->clientUrl())
            ->assertOk()
            ->assertJsonPath('data.requests.0.items_count', 1)
            ->assertJsonPath('data.requests.0.progress', 100)
            ->assertJsonPath('data.requests.0.totals_by_currency.0.currency', 'USD')
            ->assertJsonPath('data.requests.0.totals_by_currency.0.amount', '6500');

        $this->getJson($this->clientUrl("/{$requestId}"))
            ->assertOk()
            ->assertJsonPath('data.progress', 100);

        $firstItem->update(['status' => HiringRequestItemStatusEnum::CANCELLED]);
        $this->getJson($this->clientUrl())
            ->assertOk()
            ->assertJsonPath('data.requests.0.totals_by_currency', []);
    }

    public function test_client_can_view_hiring_request_when_lazy_loading_is_disabled(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())
            ->assertCreated()
            ->json('data.id');

        Model::preventLazyLoading();

        try {
            $this->getJson($this->clientUrl("/{$requestId}"))
                ->assertOk()
                ->assertJsonPath('data.id', $requestId)
                ->assertJsonPath('data.items.0.talent.notice_period_days', 30)
                ->assertJsonPath('data.items.0.talent.indicative_salary.currency.code', 'USD')
                ->assertJsonPath('data.items.0.talent.indicative_salary.maximum', 7000);

            $this->getJson("/api/v1/client/workspaces/{$this->workspace->id}/dashboard")
                ->assertOk()
                ->assertJsonPath('data.recent_hiring_requests.0.positions.0.job_title.name', 'Backend Developer')
                ->assertJsonPath('data.recent_hiring_requests.0.positions.0.professional_field.name', 'Software')
                ->assertJsonPath('data.recent_hiring_requests.0.positions.0.work_mode', 'remote');
        } finally {
            Model::preventLazyLoading(false);
        }
    }

    public function test_client_hiring_request_list_can_be_filtered_by_creation_date(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->assertCreated()->json('data.id');
        HiringRequest::query()->whereKey($requestId)->update(['created_at' => '2026-12-10 10:00:00']);

        $this->getJson($this->clientUrl().'?date_from=2026-12-11')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 0);

        $this->getJson($this->clientUrl().'?date_from=2026-12-01&date_to=2026-12-10')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.requests.0.id', $requestId);
    }

    public function test_client_can_search_hiring_requests_by_job_title_and_reference(): void
    {
        $request = $this->postJson($this->clientUrl(), $this->draftBody())->assertCreated()->json('data');

        foreach (['Backend', $request['reference']] as $search) {
            $this->getJson($this->clientUrl().'?search='.rawurlencode($search))
                ->assertOk()
                ->assertJsonPath('data.meta.total', 1)
                ->assertJsonPath('data.requests.0.id', $request['id']);
        }
        $this->getJson($this->clientUrl().'?search=Architect')->assertOk()->assertJsonPath('data.meta.total', 0);
    }

    public function test_same_talent_cannot_be_submitted_twice_while_request_is_active(): void
    {
        $this->postJson($this->clientUrl(), $this->draftBody())->assertCreated();

        $this->selectTalent();
        $this->postJson($this->clientUrl(), $this->draftBody())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseHas('workspace_talent_selections', [
            'workspace_id' => $this->workspace->id,
            'talent_id' => $this->talent->id,
        ]);
    }

    public function test_responsible_admin_starts_request_and_sends_offer_with_fixed_deadline(): void
    {
        $id = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');

        $admin = $this->adminUser('hiring-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);

        $this->postJson("/api/v1/admin/hiring-requests/{$id}/start")
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.items.0.status', 'offer')
            ->assertJsonPath('data.items.0.contract_configuration.name.en', 'Managed Contract')
            ->assertJsonPath('data.items.0.contract_configuration.name.ar', 'عقد مُدار')
            ->assertJsonPath('data.items.0.offer.is_overdue', false)
            ->assertJsonPath('data.items.0.offer.work_start_time', '09:00:00')
            ->assertJsonPath('data.items.0.offer.work_end_time', '17:00:00')
            ->assertJsonPath('data.items.0.offer.offered_by.id', $admin->id)
            ->assertJsonPath('data.items.0.offer.offered_by.full_name', 'Hiring Admin')
            ->assertJsonPath('data.available_actions', ['reassign']);

        $request = HiringRequest::query()->with('items.latestOffer')->findOrFail($id);
        $offer = $request->items->first()->latestOffer;
        $this->assertSame($admin->id, $request->assigned_admin_id);
        $this->assertSame(HiringRequestStatusEnum::ACTIVE, $request->status);
        $this->assertSame(HiringRequestItemStatusEnum::OFFER, $request->items->first()->status);
        $this->assertNotNull($offer->sent_at);
        $this->assertTrue($offer->sent_at->copy()->addHours(48)->equalTo($offer->response_due_at));

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->getJson("/api/v1/talent/hiring-offers/{$request->items->first()->id}")
            ->assertOk()
            ->assertJsonPath('data.talent.is_profile_active', true)
            ->assertJsonPath('data.company.industries.0.name', 'Technology')
            ->assertJsonPath('data.company.location', 'Egypt')
            ->assertJsonPath('data.company.website_url', 'https://hiring-workspace.example.test')
            ->assertJsonPath('data.remaining_no_response_chances', 2)
            ->assertJsonPath('data.no_response_warning.used', 0)
            ->assertJsonPath('data.no_response_warning.maximum', 2)
            ->assertJsonPath('data.no_response_warning.remaining', 2);
    }

    public function test_talent_can_optionally_explain_an_offer_rejection(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('offer-rejection-reason-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()
            ->json('data.items.0.id');

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->postJson("/api/v1/talent/hiring-offers/{$itemId}/reject", [
            'reason' => 'The offered terms do not match my expectations.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'The offered terms do not match my expectations.');

        $this->assertDatabaseHas('hiring_request_items', [
            'id' => $itemId,
            'status' => 'rejected',
            'rejection_reason' => 'The offered terms do not match my expectations.',
        ]);
        $this->assertDatabaseHas('hiring_request_events', [
            'request_item_id' => $itemId,
            'action' => 'offer_rejected',
        ]);
    }

    public function test_s06_offer_interview_and_client_decision_reaches_accepted(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('s06-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $started = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")->assertOk()->json('data');
        $itemId = $started['items'][0]['id'];

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $acceptedOffer = $this->postJson("/api/v1/talent/hiring-offers/{$itemId}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', 'interview')
            ->assertJsonPath('data.offer.start_date', now()->addDays(30)->toDateString())
            ->json('data.offer');
        $this->assertNotNull($acceptedOffer['responded_at']);
        $this->postJson("/api/v1/talent/hiring-offers/{$itemId}/reject", [
            'reason' => 'A terminal response must not be replaced.',
        ])->assertConflict();
        $this->postJson("/api/v1/talent/hiring-offers/{$itemId}/counter", [
            'salary_amount' => 7000,
        ])->assertConflict();
        $this->assertSame(1, HiringOffer::query()->where('request_item_id', $itemId)->count());

        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $interview = $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/interview/schedule", [
            'starts_at' => now()->addDay()->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.status', 'awaiting_responses')->json('data');

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->postJson("/api/v1/talent/hiring-interviews/{$interview['id']}/accept-schedule")
            ->assertOk()->assertJsonPath('data.talent_response.status', 'accepted');
        $this->postJson("/api/v1/talent/hiring-interviews/{$interview['id']}/accept-schedule")
            ->assertConflict();

        Sanctum::actingAs($this->owner, ['access', 'client']);
        $this->postJson("/api/v1/client/workspaces/{$this->workspace->id}/hiring-interviews/{$interview['id']}/accept-schedule")
            ->assertOk()->assertJsonPath('data.status', 'awaiting_admin_confirmation');

        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/interview/confirm", [
            'meeting_url' => 'https://meet.google.com/abc-defg-hij',
        ])->assertOk()->assertJsonPath('data.status', 'confirmed');

        HiringInterview::query()->where('request_item_id', $itemId)->update([
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(),
        ]);
        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/interview/start")
            ->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/interview/complete")
            ->assertOk()->assertJsonPath('data.status', 'completed');

        $this->travel(25)->hours();
        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->postJson("/api/v1/talent/hiring-request-items/{$itemId}/decision", ['decision' => 'proceed'])
            ->assertConflict();

        Sanctum::actingAs($this->owner, ['access', 'client']);
        $this->getJson($this->clientUrl("/{$requestId}"))
            ->assertOk()
            ->assertJsonPath('data.items.0.available_actions', fn (array $actions) => in_array('submit_decision', $actions, true));
        $this->postJson("/api/v1/client/workspaces/{$this->workspace->id}/hiring-request-items/{$itemId}/decision", ['decision' => 'proceed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'interview')
            ->assertJsonPath('data.client_decision', 'proceed')
            ->assertJsonPath('data.talent_decision', null);

        $this->travelBack();
        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->postJson("/api/v1/talent/hiring-request-items/{$itemId}/decision", ['decision' => 'proceed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'accepted')
            ->assertJsonPath('data.client_decision', 'proceed')
            ->assertJsonPath('data.talent_decision', 'proceed');

        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $this->deleteJson("/api/v1/admin/hiring-requests/items/{$itemId}/decision-on-behalf", [
            'party' => 'talent',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'interview')
            ->assertJsonPath('data.talent_decision', null);
        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/decision-on-behalf", [
            'party' => 'talent',
            'decision' => 'reject',
            'reason' => 'The talent declined after the interview.',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.talent_decision', 'reject');
        $this->deleteJson("/api/v1/admin/hiring-requests/items/{$itemId}/decision-on-behalf", [
            'party' => 'talent',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'interview');
        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/decision-on-behalf", [
            'party' => 'talent',
            'decision' => 'proceed',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'accepted')
            ->assertJsonPath('data.talent_decision', 'proceed');

        $this->assertDatabaseHas('hiring_request_items', [
            'id' => $itemId,
            'status' => 'accepted',
            'client_decision' => 'proceed',
            'talent_decision' => 'proceed',
        ]);
    }

    public function test_hiring_interview_confirmation_requires_a_meeting_url(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('calendar-outage-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->postJson("/api/v1/talent/hiring-offers/{$itemId}/accept")->assertOk();
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $interviewId = $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/interview/schedule", [
            'starts_at' => now()->addDay()->toIso8601String(),
        ])->assertOk()->json('data.id');
        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->postJson("/api/v1/talent/hiring-interviews/{$interviewId}/accept-schedule")->assertOk();
        Sanctum::actingAs($this->owner, ['access', 'client']);
        $this->postJson("/api/v1/client/workspaces/{$this->workspace->id}/hiring-interviews/{$interviewId}/accept-schedule")->assertOk();

        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/interview/confirm")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('meeting_url');

        $this->assertDatabaseHas('hiring_interviews', [
            'id' => $interviewId,
            'status' => 'awaiting_admin_confirmation',
            'confirmed_by_admin_id' => null,
            'confirmed_at' => null,
            'google_calendar_event_id' => null,
            'meeting_url' => null,
        ]);
        $this->assertDatabaseMissing('hiring_request_events', [
            'request_item_id' => $itemId,
            'action' => 'interview_confirmed',
        ]);
    }

    public function test_admin_interviews_list_includes_hiring_interviews_with_a_source_type(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('unified-interviews-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->postJson("/api/v1/talent/hiring-offers/{$itemId}/accept")->assertOk();

        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $interviewId = $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/interview/schedule", [
            'starts_at' => now()->addDay()->toIso8601String(),
        ])->assertOk()->json('data.id');

        $this->getJson('/api/v1/admin/interviews')
            ->assertOk()
            ->assertJsonPath('data.interviews.0.id', $interviewId)
            ->assertJsonPath('data.interviews.0.type', 'hiring_request')
            ->assertJsonPath('data.interviews.0.interview_type', 'hiring')
            ->assertJsonPath('data.interviews.0.request_item_id', $itemId);
    }

    public function test_responsible_admin_can_accept_a_talent_counter_offer(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('accept-counter-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');

        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/offers/accept-counter")
            ->assertConflict();

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $counterOfferId = $this->postJson("/api/v1/talent/hiring-offers/{$itemId}/counter", [
            'salary_amount' => 7000,
        ])->assertOk()
            ->assertJsonPath('data.offer.proposed_by', 'talent')
            ->assertJsonPath('data.offer.status', 'pending')
            ->json('data.offer.id');

        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $adminItem = $this->getJson("/api/v1/admin/hiring-requests/{$requestId}")
            ->assertOk()
            ->json('data.items.0');
        $this->assertContains('accept_counter_offer', $adminItem['available_actions']);
        $this->assertContains('send_offer', $adminItem['available_actions']);

        $accepted = $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/offers/accept-counter")
            ->assertOk()
            ->assertJsonPath('message', 'Counter offer accepted successfully.')
            ->assertJsonPath('data.status', 'interview')
            ->assertJsonPath('data.offer.id', $counterOfferId)
            ->assertJsonPath('data.offer.status', 'accepted')
            ->json('data');

        $this->assertContains('schedule_interview', $accepted['available_actions']);
        $this->assertNotContains('accept_counter_offer', $accepted['available_actions']);

        $this->assertDatabaseHas('hiring_request_events', [
            'request_item_id' => $itemId,
            'actor_user_id' => $admin->user_id,
            'action' => 'counter_offer_accepted',
        ]);
    }

    public function test_admin_salary_revision_keeps_all_previous_offer_terms(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('salary-revision-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->postJson("/api/v1/talent/hiring-offers/{$itemId}/counter", [
            'salary_amount' => 6800,
        ])->assertOk();

        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/offers", [
            'salary_amount' => 6700,
            'currency_id' => 999999,
            'work_mode' => 'hybrid',
        ])->assertOk()
            ->assertJsonPath('data.offer.salary_amount', '6700.0000')
            ->assertJsonPath('data.offer.currency.id', $this->currency->id)
            ->assertJsonPath('data.offer.work_mode', 'remote')
            ->assertJsonPath('data.offer.notice_period_days', 30)
            ->assertJsonPath('data.offer.proposed_by', 'client');

        $this->assertSame(3, HiringOffer::query()->where('request_item_id', $itemId)->count());
    }

    public function test_two_expired_offers_disable_talent_without_closing_item(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('expiry-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $item = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")->assertOk()->json('data.items.0');

        $first = HiringOffer::query()->where('request_item_id', $item['id'])->firstOrFail();
        $first->update(['response_due_at' => now()->subMinute()]);
        app(HiringOfferExpirationService::class)->expire($first->id);

        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $expiredItem = $this->getJson("/api/v1/admin/hiring-requests/{$requestId}")
            ->assertOk()
            ->json('data.items.0');
        $this->assertNotContains('hold', $expiredItem['available_actions']);
        $this->assertContains('cancel', $expiredItem['available_actions']);
        $this->postJson("/api/v1/admin/hiring-requests/items/{$item['id']}/hold", [
            'reason' => 'An expired offer must not be held.',
        ])->assertConflict();

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->getJson("/api/v1/talent/hiring-offers/{$item['id']}")
            ->assertOk()
            ->assertJsonPath('data.offer.status', 'expired')
            ->assertJsonPath('data.offer.closure_reason', 'no_response')
            ->assertJsonPath('data.no_response_warning.used', 1)
            ->assertJsonPath('data.no_response_warning.maximum', 2)
            ->assertJsonPath('data.no_response_warning.remaining', 1);

        $second = $first->replicate(['status', 'sent_at', 'response_due_at']);
        $second->status = 'pending';
        $second->sent_at = now()->subHours(49);
        $second->response_due_at = now()->subMinute();
        $second->save();
        app(HiringOfferExpirationService::class)->expire($second->id);

        $this->assertFalse($this->talent->user->fresh()->is_active);
        $this->assertSame(2, $this->talent->fresh()->offer_no_response_count);
        $this->assertSame(HiringRequestItemStatusEnum::OFFER, $this->talent->hiringRequestItems()->firstOrFail()->status);
    }

    public function test_talent_can_apologize_after_confirmation_and_admin_can_reschedule(): void
    {
        [$admin, $itemId, $interviewId] = $this->confirmedInterview();

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->postJson("/api/v1/talent/hiring-interviews/{$interviewId}/apologize", [
            'reason' => 'I cannot attend the confirmed time.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.meeting_url', null);

        $this->assertDatabaseHas('hiring_request_items', [
            'id' => $itemId,
            'status' => HiringRequestItemStatusEnum::INTERVIEW->value,
        ]);

        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/interview/schedule", [
            'starts_at' => now()->addDays(2)->toIso8601String(),
        ])->assertOk()
            ->assertJsonPath('data.id', $interviewId)
            ->assertJsonPath('data.status', 'awaiting_responses')
            ->assertJsonPath('data.talent_response.status', 'pending')
            ->assertJsonPath('data.client_response.status', 'pending');

        $this->assertDatabaseHas('hiring_request_events', [
            'request_item_id' => $itemId,
            'action' => 'interview_rescheduled',
        ]);
    }

    public function test_responsible_admin_can_record_both_interview_responses_on_behalf(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('interview-on-behalf-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->postJson("/api/v1/talent/hiring-offers/{$itemId}/accept")->assertOk();

        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $staleUpdatedAt = now()->subDay()->startOfSecond();
        HiringRequestItem::query()->whereKey($itemId)->update(['updated_at' => $staleUpdatedAt]);
        $scheduled = $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/interview/schedule", [
            'starts_at' => now()->addDay()->toIso8601String(),
        ])->assertOk()
            ->assertJsonPath('data.status', 'awaiting_responses')
            ->assertJsonPath('data.available_actions.0', 'respond_to_interview_on_behalf');
        $this->assertTrue(HiringRequestItem::query()->findOrFail($itemId)->updated_at->gt($staleUpdatedAt));

        HiringRequestItem::query()->whereKey($itemId)->update(['updated_at' => $staleUpdatedAt]);
        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/interview/respond-on-behalf", [
            'party' => 'talent',
            'response' => 'accepted',
        ])->assertOk()
            ->assertJsonPath('data.id', $scheduled->json('data.id'))
            ->assertJsonPath('data.talent_response.status', 'accepted')
            ->assertJsonPath('data.client_response.status', 'pending')
            ->assertJsonPath('data.status', 'awaiting_responses');
        $this->assertTrue(HiringRequestItem::query()->findOrFail($itemId)->updated_at->gt($staleUpdatedAt));

        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/interview/respond-on-behalf", [
            'party' => 'client',
            'response' => 'accepted',
        ])->assertOk()
            ->assertJsonPath('data.client_response.status', 'accepted')
            ->assertJsonPath('data.status', 'awaiting_admin_confirmation')
            ->assertJsonPath('data.available_actions.0', 'confirm_interview');

        $this->assertDatabaseHas('hiring_request_events', [
            'request_item_id' => $itemId,
            'actor_user_id' => $admin->user_id,
            'action' => 'interview_schedule_responded',
        ]);
    }

    public function test_admin_cannot_answer_an_offer_after_the_item_is_cancelled(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('cancelled-offer-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');

        $cancelled = $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/cancel", [
            'reason' => 'The client cancelled the request.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->json('data');

        $this->assertNotContains('respond_to_offer_on_behalf', $cancelled['available_actions']);

        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/offers/respond-on-behalf", [
            'decision' => 'accepted',
        ])->assertConflict();

        $this->assertDatabaseHas('hiring_request_items', [
            'id' => $itemId,
            'status' => HiringRequestItemStatusEnum::CANCELLED->value,
        ]);
    }

    public function test_talent_offer_list_supports_design_filters_and_options(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('filters-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")->assertOk();

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $options = $this->getJson('/api/v1/talent/hiring-offers/options')
            ->assertOk()
            ->assertJsonFragment(['value' => 'offer'])
            ->assertJsonFragment(['value' => 'pending'])
            ->assertJsonPath('data.sort_options.0.value', 'newest')
            ->assertJsonPath('data.sort_options.1.value', 'oldest')
            ->json('data');

        $this->assertSame(
            ['offer', 'interview', 'accepted', 'on_hold', 'rejected', 'cancelled', 'completed'],
            array_column($options['item_statuses'], 'value'),
        );
        $this->assertSame(
            ['pending', 'accepted', 'rejected', 'expired'],
            array_column($options['offer_statuses'], 'value'),
        );

        $this->getJson('/api/v1/talent/hiring-offers?status[]=offer&offer_status[]=pending&search=Hiring')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.company.name', 'Hiring Workspace');

        $this->getJson('/api/v1/talent/onboarding/application')
            ->assertOk()
            ->assertJsonPath('data.active_hiring_processes.value', 1)
            ->assertJsonPath('data.active_hiring_processes.current_period_count', 1)
            ->assertJsonPath('data.active_hiring_processes.previous_period_count', 0)
            ->assertJsonPath('data.active_hiring_processes.trend_percentage', null)
            ->assertJsonPath('data.active_hiring_processes.period', 'month');
    }

    public function test_counter_offer_changes_salary_only_and_keeps_previous_terms(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('remote-counter-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->postJson("/api/v1/talent/hiring-offers/{$itemId}/counter", [
            'salary_amount' => 6600,
            'currency_id' => 999999,
            'work_mode' => 'hybrid',
            'notice_period_days' => 999,
        ])->assertOk()
            ->assertJsonPath('data.offer.salary_amount', '6600.0000')
            ->assertJsonPath('data.offer.currency.id', $this->currency->id)
            ->assertJsonPath('data.offer.work_mode', 'remote')
            ->assertJsonPath('data.offer.hybrid_work_days', null)
            ->assertJsonPath('data.offer.notice_period_days', 30);
    }

    public function test_hold_and_rejection_return_actor_and_timestamp_without_invalid_hold_action(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('item-state-details-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');

        $held = $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/hold", [
            'reason' => 'Waiting for the client.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'on_hold')
            ->assertJsonPath('data.held_by.id', $admin->user_id)
            ->assertJsonPath('data.held_by.full_name', 'Hiring Admin')
            ->assertJsonPath('data.held_at', fn ($value): bool => is_string($value) && $value !== '')
            ->json('data');

        $this->assertNotContains('hold', $held['available_actions']);
        $this->assertContains('resume', $held['available_actions']);

        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/resume")->assertOk();
        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/offers/respond-on-behalf", [
            'decision' => 'rejected',
            'reason' => 'The offer was declined after client coordination.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'The offer was declined after client coordination.')
            ->assertJsonPath('data.rejected_by.id', $admin->user_id)
            ->assertJsonPath('data.rejected_by.full_name', 'Hiring Admin')
            ->assertJsonPath('data.rejected_at', fn ($value): bool => is_string($value) && $value !== '');
    }

    public function test_talent_can_sort_hiring_offers_from_oldest_or_newest(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('sort-offers-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")->assertOk();

        $oldestItem = HiringRequestItem::query()->where('hiring_request_id', $requestId)->firstOrFail();
        $oldestItem->forceFill(['created_at' => now()->subDay()])->saveQuietly();

        $newestRequest = HiringRequest::query()->findOrFail($requestId)
            ->replicate(['reference', 'created_at', 'updated_at']);
        $newestRequest->save();
        $newestItem = $oldestItem->replicate(['reference', 'created_at', 'updated_at']);
        $newestItem->hiring_request_id = $newestRequest->id;
        $newestItem->save();
        $newestOffer = $oldestItem->latestOffer->replicate(['created_at', 'updated_at']);
        $newestOffer->request_item_id = $newestItem->id;
        $newestOffer->save();

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);

        $this->getJson('/api/v1/talent/hiring-offers?sort=oldest')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $oldestItem->id)
            ->assertJsonPath('data.items.1.id', $newestItem->id);

        $this->getJson('/api/v1/talent/hiring-offers?sort=newest')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $newestItem->id)
            ->assertJsonPath('data.items.1.id', $oldestItem->id);

        $this->getJson('/api/v1/talent/hiring-offers?date_from='.now()->toDateString())
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.id', $newestItem->id);

        $this->getJson('/api/v1/talent/hiring-offers?date_to='.now()->subDay()->toDateString())
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.id', $oldestItem->id);
    }

    public function test_offer_salary_must_be_inside_talent_range(): void
    {
        $body = $this->draftBody();
        $body['items'][0]['salary_amount'] = 9000;

        $this->postJson($this->clientUrl(), $body)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.salary_amount');
    }

    public function test_contract_type_must_have_a_complete_fixed_fee(): void
    {
        ContractType::query()->where('type', 'managed')->update([
            'fee_type' => 'percentage',
            'fixed_amount' => null,
            'fixed_currency_id' => null,
            'percentage' => 10,
        ]);

        $this->postJson($this->clientUrl(), $this->draftBody())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.contract_type');

        $this->assertDatabaseCount('hiring_requests', 0);
    }

    public function test_submitted_request_snapshots_the_contract_fixed_fee(): void
    {
        $this->postJson($this->clientUrl(), $this->draftBody())
            ->assertCreated()
            ->assertJsonPath('data.items.0.offer.salary_amount', '6500.0000')
            ->assertJsonPath('data.items.0.contract_configuration.fee.type', 'fixed')
            ->assertJsonPath('data.items.0.contract_configuration.fee.fixed_amount', '500.0000')
            ->assertJsonPath('data.items.0.contract_configuration.fee.fixed_currency_id', $this->currency->id);
    }

    public function test_assign_reassign_and_responsible_admin_rules_are_enforced(): void
    {
        $id = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');

        $first = $this->adminUser('first-hiring-admin@example.test');
        $second = $this->adminUser('second-hiring-admin@example.test');
        Sanctum::actingAs($first->user, ['access', 'admin']);

        $this->postJson("/api/v1/admin/hiring-requests/{$id}/assign", ['admin_id' => $first->id])
            ->assertOk()
            ->assertJsonPath('data.assigned_admin.id', $first->id);
        $this->postJson("/api/v1/admin/hiring-requests/{$id}/reassign", ['admin_id' => $second->id])
            ->assertOk()
            ->assertJsonPath('data.assigned_admin.id', $second->id);
        $this->postJson("/api/v1/admin/hiring-requests/{$id}/start")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('hiring_request');

        Sanctum::actingAs($second->user, ['access', 'admin']);
        $this->postJson("/api/v1/admin/hiring-requests/{$id}/start")
            ->assertOk()
            ->assertJsonPath('data.status', 'active');
    }

    public function test_request_from_another_workspace_is_not_exposed(): void
    {
        $id = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $outsider = $this->clientUser('hiring-outsider@example.test');
        Sanctum::actingAs($outsider, ['access', 'client']);

        $this->getJson($this->clientUrl("/{$id}"))->assertNotFound();
    }

    public function test_client_cannot_mutate_an_item_through_another_owned_workspace(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('workspace-boundary-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');

        $otherWorkspace = $this->secondWorkspaceForOwner();
        Sanctum::actingAs($this->owner, ['access', 'client']);
        $base = "/api/v1/client/workspaces/{$otherWorkspace->id}/hiring-request-items/{$itemId}";

        $this->postJson($base.'/hold', ['reason' => 'Cross-workspace attempt.'])->assertNotFound();
        $this->postJson($base.'/cancel', ['reason' => 'Cross-workspace attempt.'])->assertNotFound();
        $this->postJson($base.'/decision', ['decision' => 'proceed'])->assertNotFound();

        $this->assertDatabaseHas('hiring_request_items', [
            'id' => $itemId,
            'status' => HiringRequestItemStatusEnum::OFFER->value,
            'hold_reason' => null,
            'cancellation_reason' => null,
            'client_decision' => null,
        ]);
    }

    public function test_talent_cannot_read_or_answer_another_talents_offer(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('talent-boundary-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');

        $otherUser = User::query()->create([
            'first_name' => 'Other', 'last_name' => 'Talent',
            'email' => 'other-hiring-talent@example.test', 'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT, 'is_active' => true,
            'email_verified_at' => now(),
        ]);
        Talent::query()->create([
            'user_id' => $otherUser->id,
            'professional_field_id' => $this->talent->professional_field_id,
            'job_title_id' => $this->talent->job_title_id,
        ]);
        Sanctum::actingAs($otherUser, ['access', 'talent']);
        $base = "/api/v1/talent/hiring-offers/{$itemId}";

        $this->getJson($base)->assertNotFound();
        $this->postJson($base.'/accept')->assertNotFound();
        $this->postJson($base.'/reject')->assertNotFound();
        $this->postJson($base.'/counter', [
            'salary_amount' => 6500,
        ])->assertNotFound();

        $this->assertDatabaseHas('hiring_request_items', [
            'id' => $itemId,
            'talent_id' => $this->talent->id,
            'status' => HiringRequestItemStatusEnum::OFFER->value,
        ]);
        $this->assertDatabaseHas('hiring_offers', [
            'request_item_id' => $itemId,
            'status' => 'pending',
            'proposed_by' => 'client',
        ]);
        $this->assertSame(1, HiringOffer::query()->where('request_item_id', $itemId)->count());
    }

    public function test_client_cannot_read_or_answer_an_interview_through_another_workspace(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('interview-boundary-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');
        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->postJson("/api/v1/talent/hiring-offers/{$itemId}/accept")->assertOk();
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $interviewId = $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/interview/schedule", [
            'starts_at' => now()->addDay()->toIso8601String(),
        ])->assertOk()->json('data.id');

        $otherWorkspace = $this->secondWorkspaceForOwner();
        Sanctum::actingAs($this->owner, ['access', 'client']);
        $base = "/api/v1/client/workspaces/{$otherWorkspace->id}/hiring-interviews/{$interviewId}";

        $this->getJson($base)->assertNotFound();
        $this->postJson($base.'/accept-schedule')->assertNotFound();
        $this->postJson($base.'/request-schedule-change', ['reason' => 'Cross-workspace attempt.'])->assertNotFound();
        $this->postJson($base.'/apologize', ['reason' => 'Cross-workspace attempt.'])->assertNotFound();

        $this->assertDatabaseHas('hiring_interviews', [
            'id' => $interviewId,
            'client_response' => 'pending',
            'client_response_reason' => null,
        ]);
    }

    public function test_admin_cannot_mutate_an_item_assigned_to_another_admin(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $responsible = $this->adminUser('responsible-boundary-admin@example.test');
        $otherAdmin = $this->adminUser('other-boundary-admin@example.test');
        Sanctum::actingAs($responsible->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');

        Sanctum::actingAs($otherAdmin->user, ['access', 'admin']);
        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/hold", [
            'reason' => 'Not my assigned request.',
        ])->assertNotFound();
        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/cancel", [
            'reason' => 'Not my assigned request.',
        ])->assertNotFound();

        $this->assertDatabaseHas('hiring_request_items', [
            'id' => $itemId,
            'status' => HiringRequestItemStatusEnum::OFFER->value,
            'hold_reason' => null,
            'cancellation_reason' => null,
        ]);
    }

    public function test_admin_completes_finalized_request_and_client_reads_hired_talent(): void
    {
        $this->talent->update([
            'phone_country_code' => '+20',
            'phone_number' => '1000000000',
            'linkedin_url' => 'https://www.linkedin.com/in/hired-talent',
            'years_of_experience' => 6,
        ]);
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('complete-hiring-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');

        $respondedAt = now()->subDays(2)->startOfDay();
        HiringRequestItem::query()->findOrFail($itemId)->update(['status' => HiringRequestItemStatusEnum::ACCEPTED]);
        HiringOffer::query()->where('request_item_id', $itemId)->latest('id')->firstOrFail()->update([
            'status' => 'accepted',
            'responded_at' => $respondedAt,
        ]);

        $this->getJson("/api/v1/admin/hiring-requests/{$requestId}")
            ->assertOk()
            ->assertJsonPath('data.available_actions', ['reassign', 'complete']);
        $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/complete")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.available_actions', []);

        Sanctum::actingAs($this->owner, ['access', 'client']);
        $this->getJson("/api/v1/client/workspaces/{$this->workspace->id}/hired-talents")
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.talents.0.id', $itemId)
            ->assertJsonPath('data.talents.0.talent.full_name', 'Hidden Talent')
            ->assertJsonPath('data.talents.0.talent.email', 'hiring-talent@example.test')
            ->assertJsonPath('data.talents.0.talent.phone', '+20 1000000000')
            ->assertJsonPath('data.talents.0.talent.linkedin_url', 'https://www.linkedin.com/in/hired-talent')
            ->assertJsonPath('data.talents.0.start_date', $respondedAt->copy()->addDays(30)->toDateString());

        $this->getJson("/api/v1/client/workspaces/{$this->workspace->id}/hired-talents/{$itemId}")
            ->assertOk()
            ->assertJsonPath('data.hiring_request.id', $requestId)
            ->assertJsonPath('data.available_actions', ['view']);

        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $this->getJson("/api/v1/admin/clients/{$this->workspace->owner_client_id}/workspaces/{$this->workspace->id}/hired-talents")
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.talents.0.id', $itemId);
        $this->getJson("/api/v1/admin/clients/{$this->workspace->owner_client_id}/workspaces/{$this->workspace->id}/hired-talents/{$itemId}")
            ->assertOk()
            ->assertJsonPath('data.id', $itemId);
    }

    public function test_rejected_item_returns_three_marketplace_replacements_with_same_job_title(): void
    {
        foreach (range(1, 4) as $index) {
            $user = User::query()->create([
                'first_name' => 'Replacement', 'last_name' => (string) $index,
                'email' => "replacement-{$index}@example.test", 'password' => 'Password123!',
                'type' => PortalTypeEnum::TALENT, 'is_active' => true, 'email_verified_at' => now(),
            ]);
            $talent = Talent::query()->create([
                'user_id' => $user->id,
                'professional_field_id' => $this->talent->professional_field_id,
                'job_title_id' => $this->talent->job_title_id,
                'years_of_experience' => $index,
                'is_profile_active' => true,
            ]);
            TalentApplication::query()->create([
                'talent_id' => $talent->id,
                'status' => TalentApplicationStatusEnum::ACCEPTED,
                'submitted_at' => now()->subDay(),
                'review_decided_at' => now(),
                'profile_completion_at_submission' => 100,
            ]);
        }

        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $item = HiringRequest::query()->with('items')->findOrFail($requestId)->items->firstOrFail();
        $item->update(['status' => HiringRequestItemStatusEnum::REJECTED]);

        $this->getJson("/api/v1/client/workspaces/{$this->workspace->id}/hiring-request-items/{$item->id}/suggested-replacements")
            ->assertOk()
            ->assertJsonCount(3, 'data.suggested_replacements')
            ->assertJsonPath('data.suggested_replacements.0.job_title.name', 'Backend Developer')
            ->assertJsonMissingPath('data.suggested_replacements.0.full_name');
    }

    public function test_client_can_send_the_previous_offer_to_an_eligible_replacement(): void
    {
        $replacementUser = User::query()->create([
            'first_name' => 'Replacement', 'last_name' => 'Talent',
            'email' => 'replacement-offer@example.test', 'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT, 'is_active' => true, 'email_verified_at' => now(),
        ]);
        $replacement = Talent::query()->create([
            'user_id' => $replacementUser->id,
            'professional_field_id' => $this->talent->professional_field_id,
            'job_title_id' => $this->talent->job_title_id,
            'years_of_experience' => 5,
            'is_profile_active' => true,
            'expected_salary_min' => 5000,
            'expected_salary_max' => 7000,
            'expected_currency_id' => $this->currency->id,
            'notice_period_days' => 21,
        ]);
        TalentApplication::query()->create([
            'talent_id' => $replacement->id,
            'status' => TalentApplicationStatusEnum::ACCEPTED,
            'submitted_at' => now()->subDay(),
            'review_decided_at' => now(),
            'profile_completion_at_submission' => 100,
        ]);

        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('replacement-offer-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()
            ->json('data.items.0.id');
        HiringRequestItem::query()->whereKey($itemId)->update(['status' => HiringRequestItemStatusEnum::REJECTED]);
        HiringOffer::query()->where('request_item_id', $itemId)->latest('id')->firstOrFail()->update([
            'status' => 'rejected',
            'responded_at' => now(),
        ]);

        Sanctum::actingAs($this->owner, ['access', 'client']);
        $this->postJson(
            "/api/v1/client/workspaces/{$this->workspace->id}/hiring-request-items/{$itemId}/replacement-offers",
            ['talent_id' => $replacement->id, 'use_previous_offer' => true],
        )->assertCreated()
            ->assertJsonPath('data.status', 'offer')
            ->assertJsonPath('data.talent.id', $replacement->id)
            ->assertJsonPath('data.offer.salary_amount', '6500.0000')
            ->assertJsonPath('data.offer.work_mode', 'remote')
            ->assertJsonPath('data.offer.notice_period_days', 30);

        $this->assertDatabaseHas('hiring_request_events', [
            'hiring_request_id' => $requestId,
            'action' => 'offer_sent',
        ]);
    }

    public function test_cancelled_item_exposes_actor_and_date_without_changing_existing_fields(): void
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('cancellation-details-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');

        Sanctum::actingAs($this->owner, ['access', 'client']);
        $this->postJson("/api/v1/client/workspaces/{$this->workspace->id}/hiring-request-items/{$itemId}/cancel", [
            'reason' => 'Position filled internally.',
        ])->assertOk()
            ->assertJsonPath('data.cancellation_reason', 'Position filled internally.')
            ->assertJsonPath('data.cancelled_by.id', $this->owner->id)
            ->assertJsonPath('data.cancelled_by.full_name', 'Client Owner')
            ->assertJsonPath('data.cancelled_at', fn ($value): bool => is_string($value) && $value !== '');
    }

    private function draftBody(): array
    {
        return ['items' => [[
            'talent_id' => $this->talent->id,
            'contract_type' => 'managed',
            'interview_required' => true,
            'salary_amount' => 6500,
            'currency_id' => $this->currency->id,
        ]]];
    }

    /** @return array{Admin, int, int} */
    private function confirmedInterview(): array
    {
        $requestId = $this->postJson($this->clientUrl(), $this->draftBody())->json('data.id');
        $admin = $this->adminUser('reschedule-admin@example.test');
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $itemId = $this->postJson("/api/v1/admin/hiring-requests/{$requestId}/start")
            ->assertOk()->json('data.items.0.id');

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->postJson("/api/v1/talent/hiring-offers/{$itemId}/accept")->assertOk();
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $interviewId = $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/interview/schedule", [
            'starts_at' => now()->addDay()->toIso8601String(),
        ])->assertOk()->json('data.id');

        Sanctum::actingAs($this->talent->user, ['access', 'talent']);
        $this->postJson("/api/v1/talent/hiring-interviews/{$interviewId}/accept-schedule")->assertOk();
        Sanctum::actingAs($this->owner, ['access', 'client']);
        $this->postJson("/api/v1/client/workspaces/{$this->workspace->id}/hiring-interviews/{$interviewId}/accept-schedule")->assertOk();
        Sanctum::actingAs($admin->user, ['access', 'admin']);
        $this->postJson("/api/v1/admin/hiring-requests/items/{$itemId}/interview/confirm", [
            'meeting_url' => 'https://meet.google.com/abc-defg-hij',
        ])->assertOk();

        return [$admin, $itemId, $interviewId];
    }

    private function selectTalent(): void
    {
        WorkspaceTalentSelection::query()->updateOrCreate([
            'workspace_id' => $this->workspace->id,
            'talent_id' => $this->talent->id,
        ], ['added_by_member_id' => $this->member->id]);
    }

    private function secondWorkspaceForOwner(): Workspace
    {
        $workspace = Workspace::query()->create([
            'owner_client_id' => $this->owner->client->id,
            'name' => 'Other Owned Workspace',
            'description' => 'Used to verify nested resource boundaries.',
            'is_company' => false,
            'country_id' => $this->workspace->country_id,
            'size_band' => '1-10',
        ]);
        $member = WorkspaceMember::query()->create([
            'workspace_id' => $workspace->id,
            'client_id' => $this->owner->client->id,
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
        $user = User::query()->create([
            'first_name' => 'Client', 'last_name' => 'Owner',
            'email' => $email, 'password' => 'Password123!',
            'type' => PortalTypeEnum::CLIENT, 'is_active' => true,
            'email_verified_at' => now(),
        ]);
        Client::query()->create(['user_id' => $user->id]);

        return $user->load('client');
    }

    private function adminUser(string $email): Admin
    {
        $user = User::query()->create([
            'first_name' => 'Hiring', 'last_name' => 'Admin',
            'email' => $email, 'password' => 'Password123!',
            'type' => PortalTypeEnum::ADMIN, 'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $user->syncRoles([
            Role::query()->where('name', 'admin')->where('portal', PortalTypeEnum::ADMIN->value)->firstOrFail(),
        ]);

        return Admin::query()->create(['user_id' => $user->id])->load('user');
    }

    private function clientUrl(string $suffix = ''): string
    {
        return "/api/v1/client/workspaces/{$this->workspace->id}/hiring-requests{$suffix}";
    }
}
