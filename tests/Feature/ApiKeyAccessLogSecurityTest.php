<?php

namespace Tests\Feature;

use App\Support\Security\ApiKeyAccessEventPruner;
use Ejarnutowski\LaravelApiKey\Models\ApiKey;
use Ejarnutowski\LaravelApiKey\Models\ApiKeyAccessEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiKeyAccessLogSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_api_key_access_is_logged_without_query_parameters_or_key_value(): void
    {
        $apiKey = $this->createApiKey();

        $this->postJson('/api/v1/auth/talent/login?token=sensitive-value', [], [
            'X-Authorization' => $apiKey->key,
        ])->assertUnprocessable();

        $event = ApiKeyAccessEvent::query()->sole();

        $this->assertSame($apiKey->id, $event->api_key_id);
        $this->assertSame('POST /api/v1/auth/talent/login', $event->url);
        $this->assertStringNotContainsString('sensitive-value', $event->url);
        $this->assertStringNotContainsString($apiKey->key, $event->url);
    }

    public function test_invalid_api_key_is_not_logged(): void
    {
        $this->postJson('/api/v1/auth/talent/login', [], [
            'X-Authorization' => 'invalid-api-key',
        ])->assertUnauthorized();

        $this->assertDatabaseCount('api_key_access_events', 0);
    }

    public function test_access_logging_can_be_disabled_without_blocking_the_request(): void
    {
        config()->set('security.api_key_access_log.enabled', false);
        $apiKey = $this->createApiKey();

        $this->postJson('/api/v1/auth/talent/login', [], [
            'X-Authorization' => $apiKey->key,
        ])->assertUnprocessable();

        $this->assertDatabaseCount('api_key_access_events', 0);
    }

    public function test_pruner_deletes_only_events_older_than_the_retention_period(): void
    {
        config()->set('security.api_key_access_log.retention_days', 30);
        $apiKey = $this->createApiKey();

        $oldEvent = $this->createAccessEvent($apiKey, now()->subDays(31));
        $recentEvent = $this->createAccessEvent($apiKey, now()->subDays(29));

        $this->assertSame(1, app(ApiKeyAccessEventPruner::class)->prune());
        $this->assertDatabaseMissing('api_key_access_events', ['id' => $oldEvent->id]);
        $this->assertDatabaseHas('api_key_access_events', ['id' => $recentEvent->id]);
    }

    private function createApiKey(): ApiKey
    {
        $apiKey = new ApiKey;
        $apiKey->name = 'security-test';
        $apiKey->key = ApiKey::generate();
        $apiKey->active = true;
        $apiKey->saveQuietly();

        return $apiKey;
    }

    private function createAccessEvent(ApiKey $apiKey, \DateTimeInterface $createdAt): ApiKeyAccessEvent
    {
        $event = new ApiKeyAccessEvent;
        $event->api_key_id = $apiKey->id;
        $event->ip_address = '127.0.0.1';
        $event->url = 'GET /api/v1/public/website';
        $event->created_at = $createdAt;
        $event->updated_at = $createdAt;
        $event->save();

        return $event;
    }
}
