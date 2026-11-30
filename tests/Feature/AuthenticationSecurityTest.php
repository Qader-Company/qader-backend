<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiKey;
use App\Modules\V1\Authentication\Domain\Services\TokenIssuer;
use App\Modules\V1\Authentication\Domain\ValueObjects\TokenTypeEnum;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(CheckApiKey::class);
    }

    public function test_refresh_rotation_revokes_the_previous_token_family(): void
    {
        $user = $this->createTalentUser();
        $original = $this->issueTokenPair($user);

        $rotatedResponse = $this->withToken($original['refresh_token']['token'])
            ->postJson('/api/v1/auth/talent/refresh')
            ->assertOk();

        $rotatedAccessToken = $rotatedResponse->json('data.access_token.token');
        $this->forgetAuthenticationState();

        $this->withToken($original['refresh_token']['token'])
            ->postJson('/api/v1/auth/talent/refresh')
            ->assertUnauthorized();

        $this->forgetAuthenticationState();
        $this->withToken($original['access_token']['token'])
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();

        $this->forgetAuthenticationState();
        $this->withToken($rotatedAccessToken)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id);
    }

    public function test_logout_revokes_access_and_refresh_tokens_from_the_current_family(): void
    {
        $user = $this->createTalentUser();
        $tokens = $this->issueTokenPair($user);

        $this->withToken($tokens['access_token']['token'])
            ->deleteJson('/api/v1/auth/logout')
            ->assertOk();

        $this->forgetAuthenticationState();
        $this->withToken($tokens['access_token']['token'])
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();

        $this->forgetAuthenticationState();
        $this->withToken($tokens['refresh_token']['token'])
            ->postJson('/api/v1/auth/talent/refresh')
            ->assertUnauthorized();

        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $user->id,
        ]);
    }

    public function test_password_reset_revokes_every_existing_token_and_the_reset_token_itself(): void
    {
        $user = $this->createTalentUser();
        $existingSession = $this->issueTokenPair($user);
        $resetToken = app(TokenIssuer::class)->create(
            $user,
            PortalTypeEnum::TALENT,
            TokenTypeEnum::RESET_PASSWORD_TOKEN,
        );

        $this->withToken($resetToken['token'])
            ->postJson('/api/v1/auth/talent/reset-password', [
                'password' => 'NewPassword456!',
                'password_confirmation' => 'NewPassword456!',
            ])
            ->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', [
            'tokenable_id' => $user->id,
        ]);
        $this->forgetAuthenticationState();
        $this->withToken($existingSession['access_token']['token'])
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized();
        $this->forgetAuthenticationState();
        $this->withToken($resetToken['token'])
            ->postJson('/api/v1/auth/talent/reset-password', [
                'password' => 'AnotherPassword789!',
                'password_confirmation' => 'AnotherPassword789!',
            ])
            ->assertUnauthorized();
        $this->assertTrue(Hash::check('NewPassword456!', $user->fresh()->password));
    }

    public function test_password_reset_verification_does_not_reveal_whether_an_email_exists(): void
    {
        $user = $this->createTalentUser();
        $payload = ['otp' => '999999'];

        $existingResponse = $this->postJson('/api/v1/auth/talent/reset-password-verification', [
            ...$payload,
            'email' => $user->email,
        ]);
        $missingResponse = $this->postJson('/api/v1/auth/talent/reset-password-verification', [
            ...$payload,
            'email' => 'missing-auth-user@example.test',
        ]);

        $existingResponse->assertStatus(400);
        $missingResponse->assertStatus(400);
        $this->assertSame($existingResponse->json('message'), $missingResponse->json('message'));
        $this->assertSame(__('auth.invalid_otp'), $missingResponse->json('message'));
    }

    public function test_login_uses_the_same_response_for_unknown_inactive_and_wrong_password_accounts(): void
    {
        $activeUser = $this->createTalentUser();
        $inactiveUser = $this->createTalentUser('inactive-auth-user@example.test', false);

        $unknown = $this->postJson('/api/v1/auth/talent/login', [
            'email' => 'unknown-auth-user@example.test',
            'password' => 'Password123!',
        ]);
        $inactive = $this->postJson('/api/v1/auth/talent/login', [
            'email' => $inactiveUser->email,
            'password' => 'Password123!',
        ]);
        $wrongPassword = $this->postJson('/api/v1/auth/talent/login', [
            'email' => $activeUser->email,
            'password' => 'WrongPassword123!',
        ]);

        foreach ([$unknown, $inactive, $wrongPassword] as $response) {
            $response->assertUnauthorized();
            $this->assertSame(__('auth.credentials_mismatch'), $response->json('message'));
        }
    }

    private function createTalentUser(
        string $email = 'authentication-security@example.test',
        bool $active = true,
    ): User {
        return User::query()->create([
            'first_name' => 'Authentication',
            'last_name' => 'Security',
            'email' => $email,
            'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT,
            'is_active' => $active,
            'email_verified_at' => now(),
        ]);
    }

    /** @return array{access_token: array{token: string, ttl: mixed}, refresh_token: array{token: string, ttl: mixed}} */
    private function issueTokenPair(User $user): array
    {
        return app(TokenIssuer::class)->refreshToken(
            $user,
            PortalTypeEnum::TALENT,
        );
    }

    private function forgetAuthenticationState(): void
    {
        $this->app['auth']->forgetGuards();
    }
}
