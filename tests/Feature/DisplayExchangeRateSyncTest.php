<?php

namespace Tests\Feature;

use App\Modules\V1\Currencies\Application\Services\DisplayExchangeRateSyncService;
use App\Modules\V1\Currencies\Domain\Models\Currency;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class DisplayExchangeRateSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_uses_frankfurter_when_the_primary_provider_fails(): void
    {
        $this->currencies();
        config()->set('services.exchange_rates.exchange_rate_api.api_key', 'test-key');
        Http::fake([
            'https://v6.exchangerate-api.com/*' => Http::response(['result' => 'error'], 503),
            'https://api.frankfurter.dev/v2/rates*' => Http::response([
                ['date' => '2026-12-10', 'base' => 'USD', 'quote' => 'EGP', 'rate' => 50],
                ['date' => '2026-12-10', 'base' => 'USD', 'quote' => 'SAR', 'rate' => 3.75],
            ]),
        ]);

        $snapshot = app(DisplayExchangeRateSyncService::class)->sync();

        $this->assertSame('frankfurter', $snapshot->provider);
        $this->assertSame(50.0, $snapshot->rate('EGP'));
        $this->assertSame('frankfurter', Cache::get(DisplayExchangeRateSyncService::CACHE_KEY_PREFIX.'USD')['provider']);
    }

    public function test_it_keeps_the_previous_snapshot_when_both_providers_fail(): void
    {
        $this->currencies();
        config()->set('services.exchange_rates.exchange_rate_api.api_key', 'test-key');
        $cacheKey = DisplayExchangeRateSyncService::CACHE_KEY_PREFIX.'USD';
        $previous = [
            'base' => 'USD',
            'provider' => 'exchange_rate_api',
            'effective_at' => '2026-12-09T00:00:00Z',
            'fetched_at' => '2026-12-09T01:00:00Z',
            'rates' => ['USD' => 1, 'EGP' => 50, 'SAR' => 3.75],
        ];
        Cache::forever($cacheKey, $previous);
        Http::fake(fn () => Http::response([], 503));

        try {
            app(DisplayExchangeRateSyncService::class)->sync();
            $this->fail('The synchronization should have failed.');
        } catch (RuntimeException) {
            $this->assertSame($previous, Cache::get($cacheKey));
        }
    }

    private function currencies(): void
    {
        foreach (['USD', 'EGP', 'SAR'] as $code) {
            Currency::query()->create([
                'code' => $code,
                'symbol' => $code,
                'is_active' => true,
                'en' => ['name' => $code],
                'ar' => ['name' => $code],
            ]);
        }
    }
}
