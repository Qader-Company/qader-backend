<?php

namespace Tests\Feature;

use App\Modules\V1\Clients\Domain\Models\Client;
use App\Modules\V1\Countries\Domain\Models\Country;
use App\Modules\V1\HiringRequests\Domain\Models\HiringInterview;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequest;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestItem;
use App\Modules\V1\Payments\Domain\Models\Payment;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Workspaces\Application\Services\WorkspaceService;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use Database\Seeders\ClientFlowTestDataSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientFlowTestDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_prepares_repeatable_client_flow_fixtures(): void
    {
        $this->seed(DatabaseSeeder::class);
        $owner = Client::query()
            ->whereHas('user', fn ($query) => $query->where('email', 'client@qader.test'))
            ->firstOrFail();
        $country = Country::query()->firstOrFail();

        foreach (range(1, 3) as $number) {
            Workspace::query()->create([
                'owner_client_id' => $owner->id,
                'name' => "QA Workspace {$number}",
                'description' => 'Seeder test workspace.',
                'is_company' => false,
                'country_id' => $country->id,
                'size_band' => '1-10',
            ]);
        }

        $this->seed(ClientFlowTestDataSeeder::class);
        $this->seed(ClientFlowTestDataSeeder::class);

        $expertTalent = Talent::query()->whereHas('user', fn ($query) => $query
            ->where('email', 'talent@qader.test'))
            ->firstOrFail();

        $this->assertDatabaseHas('payments', [
            'owner_client_id' => $owner->id,
            'talent_id' => $expertTalent->id,
            'service' => 'qader_expert_opinion',
            'status' => 'paid',
        ]);
        $this->assertSame(1, Payment::query()->where('talent_id', $expertTalent->id)->count());
        $this->assertDatabaseHas('hiring_requests', [
            'reference' => 'HR-QA-HIRED',
            'workspace_id' => 3,
            'status' => 'completed',
        ]);
        $this->assertDatabaseHas('hiring_request_items', [
            'reference' => 'RI-QA-HIRED',
            'talent_id' => $expertTalent->id,
            'status' => 'accepted',
        ]);
        $this->assertDatabaseHas('hiring_interviews', [
            'status' => 'confirmed',
            'meeting_url' => 'https://meet.google.com/qa-client-flow',
        ]);
        $this->assertDatabaseHas('hiring_request_items', [
            'reference' => 'RI-QA-REJECTED',
            'status' => 'rejected',
        ]);
        $this->assertSame(3, HiringRequest::query()->where('reference', 'like', 'HR-QA-%')->count());
        $this->assertSame(3, HiringRequestItem::query()->where('reference', 'like', 'RI-QA-%')->count());
        $this->assertSame(1, HiringInterview::query()->count());
        $this->assertSame(3, User::query()->where('email', 'like', 'qa.client-flow.%')->count());

        $dashboard = app(WorkspaceService::class)->dashboard(
            $owner->user,
            Workspace::query()->findOrFail(3),
        );
        $this->assertSame(2, $dashboard['active_hiring_requests']);
        $this->assertCount(3, $dashboard['recent_hiring_requests']);
        $this->assertSame(100, collect($dashboard['recent_hiring_requests'])->firstWhere('reference', 'HR-QA-HIRED')['progress']);
        $this->assertCount(1, $dashboard['team']);
        $this->assertSame($expertTalent->id, $dashboard['team'][0]['talent']['id']);
    }
}
