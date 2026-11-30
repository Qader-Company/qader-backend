<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiKey;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HttpSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(CheckApiKey::class);
        config()->set('cors.allowed_origins', [
            'https://qader-frontend.vercel.app',
            'https://qadereg.com',
        ]);
    }

    public function test_model_not_found_response_does_not_expose_model_or_identifier(): void
    {
        $user = User::query()->create([
            'first_name' => 'Security',
            'last_name' => 'Talent',
            'email' => 'http-security-talent@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        Talent::query()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user, ['access', 'talent']);

        $response = $this->getJson('/api/v1/talent/hiring-offers/999999');

        $response
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'api.not_found');
        $this->assertStringNotContainsString('HiringRequestItem', $response->getContent());
        $this->assertStringNotContainsString('999999', $response->getContent());
    }

    public function test_api_responses_include_security_headers(): void
    {
        $this->getJson('/api/v1/missing-security-test-route')
            ->assertNotFound()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->assertHeader('Content-Security-Policy')
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_https_responses_include_hsts(): void
    {
        $this->getJson('https://localhost/api/v1/missing-security-test-route')
            ->assertNotFound()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_welcome_page_assets_are_allowed_by_the_content_security_policy(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('storage/images/qader-logo.png', false)
            ->assertHeader(
                'Content-Security-Policy',
                "default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; font-src 'self'; connect-src 'self'",
            );
    }

    public function test_approved_origins_receive_cors_headers_for_preflight_requests(): void
    {
        foreach (config('cors.allowed_origins') as $origin) {
            $this->withHeaders([
                'Origin' => $origin,
                'Access-Control-Request-Method' => 'POST',
                'Access-Control-Request-Headers' => 'Content-Type, X-Authorization, Authorization',
            ])->options('/api/v1/auth/talent/login')
                ->assertNoContent()
                ->assertHeader('Access-Control-Allow-Origin', $origin);
        }
    }

    public function test_unknown_origin_does_not_receive_cors_permission(): void
    {
        $this->withHeaders([
            'Origin' => 'https://attacker.example',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'Content-Type, X-Authorization, Authorization',
        ])->options('/api/v1/auth/talent/login')
            ->assertNoContent()
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }
}
