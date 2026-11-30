<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiKey;
use App\Modules\V1\AccessControl\Domain\Models\WorkspaceRole;
use App\Modules\V1\Clients\Domain\Models\Client;
use App\Modules\V1\Countries\Domain\Models\Country;
use App\Modules\V1\Payments\Domain\Models\Payment;
use App\Modules\V1\Payments\Domain\ValueObjects\PaidServiceEnum;
use App\Modules\V1\Payments\Domain\ValueObjects\PaymentStatusEnum;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use App\Modules\V1\Workspaces\Domain\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

class AuthorizationBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(CheckApiKey::class);
    }

    public function test_talent_token_cannot_access_admin_routes(): void
    {
        [, $token] = $this->userWithToken(PortalTypeEnum::TALENT);

        $this->withToken($token)
            ->getJson('/api/v1/admin/dashboard')
            ->assertForbidden();
    }

    public function test_client_token_cannot_access_talent_routes(): void
    {
        [, $token] = $this->userWithToken(PortalTypeEnum::CLIENT);

        $this->withToken($token)
            ->getJson('/api/v1/talent/profile')
            ->assertForbidden();
    }

    public function test_admin_token_cannot_access_client_routes(): void
    {
        [, $token] = $this->userWithToken(PortalTypeEnum::ADMIN);

        $this->withToken($token)
            ->getJson('/api/v1/client/workspaces')
            ->assertForbidden();
    }

    public function test_existing_token_cannot_be_used_after_the_account_is_disabled(): void
    {
        [$user, $token] = $this->userWithToken(PortalTypeEnum::TALENT);
        $user->forceFill(['is_active' => false])->save();

        $this->withToken($token)
            ->getJson('/api/v1/talent/notifications/unread-count')
            ->assertForbidden()
            ->assertJsonPath('message', __('auth.account_inactive'));

        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $user->id,
        ]);
    }

    public function test_admin_without_permission_cannot_access_protected_admin_module(): void
    {
        [, $token] = $this->userWithToken(PortalTypeEnum::ADMIN);

        $this->withToken($token)
            ->getJson('/api/v1/admin/clients/options')
            ->assertForbidden();
    }

    public function test_talent_cannot_read_another_talents_payment_by_reference(): void
    {
        [$owner] = $this->userWithToken(PortalTypeEnum::TALENT);
        [, $attackerToken] = $this->userWithToken(PortalTypeEnum::TALENT);
        $payment = Payment::query()->create([
            'reference' => (string) Str::uuid(),
            'purchase_key' => hash('sha256', 'authorization-payment-boundary'),
            'payer_user_id' => $owner->id,
            'service' => PaidServiceEnum::PROFILE_EXPERT_REVIEW,
            'amount' => '100.0000',
            'currency' => 'EGP',
            'status' => PaymentStatusEnum::PAID,
            'paid_at' => now(),
        ]);

        $this->withToken($attackerToken)
            ->getJson("/api/v1/talent/payments/{$payment->reference}")
            ->assertNotFound()
            ->assertJsonMissing(['reference' => $payment->reference]);
    }

    public function test_talent_cannot_download_media_owned_by_another_talent(): void
    {
        [$owner] = $this->userWithToken(PortalTypeEnum::TALENT);
        [$attacker, $attackerToken] = $this->userWithToken(PortalTypeEnum::TALENT);
        $ownerProfile = Talent::query()->create(['user_id' => $owner->id]);
        Talent::query()->create(['user_id' => $attacker->id]);
        $media = Media::query()->create([
            'model_type' => Talent::class,
            'model_id' => $ownerProfile->id,
            'uuid' => (string) Str::uuid(),
            'collection_name' => 'cv',
            'name' => 'private-cv',
            'file_name' => 'private-cv.pdf',
            'mime_type' => 'application/pdf',
            'disk' => 'local',
            'conversions_disk' => 'local',
            'size' => 128,
            'manipulations' => [],
            'custom_properties' => [],
            'generated_conversions' => [],
            'responsive_images' => [],
            'order_column' => 1,
        ]);

        $this->withToken($attackerToken)
            ->getJson("/api/v1/talent/profile/media/{$media->id}/download")
            ->assertNotFound();
    }

    public function test_client_cannot_read_a_payment_owned_by_another_client_account(): void
    {
        [$firstOwner, $firstWorkspace, $firstToken] = $this->clientWorkspace();
        [, $secondWorkspace, $secondToken] = $this->clientWorkspace();
        $payment = Payment::query()->create([
            'reference' => (string) Str::uuid(),
            'purchase_key' => hash('sha256', 'client-payment-owner-boundary'),
            'payer_user_id' => $firstOwner->user_id,
            'owner_client_id' => $firstOwner->id,
            'service' => PaidServiceEnum::QADER_EXPERT_OPINION,
            'amount' => '250.0000',
            'currency' => 'EGP',
            'status' => PaymentStatusEnum::PAID,
            'paid_at' => now(),
        ]);

        $this->withToken($firstToken)
            ->getJson("/api/v1/client/workspaces/{$firstWorkspace->id}/payments/{$payment->reference}")
            ->assertOk()
            ->assertJsonPath('data.reference', $payment->reference);

        $this->withToken($secondToken)
            ->getJson("/api/v1/client/workspaces/{$secondWorkspace->id}/payments/{$payment->reference}")
            ->assertNotFound()
            ->assertJsonMissing(['reference' => $payment->reference]);
    }

    /** @return array{User, string} */
    private function userWithToken(PortalTypeEnum $portal): array
    {
        $user = User::query()->create([
            'first_name' => ucfirst($portal->value),
            'last_name' => 'Boundary',
            'email' => Str::uuid().'@example.test',
            'password' => 'Password123!',
            'type' => $portal,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $token = $user->createToken($portal->value, ['access', $portal->value]);

        return [$user, $token->plainTextToken];
    }

    /** @return array{Client, Workspace, string} */
    private function clientWorkspace(): array
    {
        [$user, $token] = $this->userWithToken(PortalTypeEnum::CLIENT);
        $client = Client::query()->create(['user_id' => $user->id]);
        $country = Country::query()->firstOrCreate(
            ['code' => 'EG'],
            [
                'is_active' => true,
                'en' => ['name' => 'Egypt'],
                'ar' => ['name' => 'مصر'],
            ],
        );
        $workspace = Workspace::query()->create([
            'owner_client_id' => $client->id,
            'name' => 'Boundary Workspace '.Str::random(6),
            'description' => 'Authorization boundary workspace.',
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
        $role = WorkspaceRole::query()->create([
            'workspace_id' => $workspace->id,
            'key' => 'owner',
            'name_en' => 'Owner',
            'name_ar' => 'المالك',
            'is_active' => true,
        ]);
        $member->roles()->attach($role);

        return [$client, $workspace, $token];
    }
}
