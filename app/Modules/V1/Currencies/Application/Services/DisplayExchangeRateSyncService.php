<?php

namespace App\Modules\V1\Currencies\Application\Services;

use App\Modules\V1\Currencies\Application\Contracts\ExchangeRateProviderInterface;
use App\Modules\V1\Currencies\Application\DTOs\ExchangeRateSnapshot;
use App\Modules\V1\Currencies\Domain\Models\Currency;
use App\Modules\V1\Currencies\Infrastructure\ExchangeRates\ExchangeRateApiProvider;
use App\Modules\V1\Currencies\Infrastructure\ExchangeRates\FrankfurterExchangeRateProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class DisplayExchangeRateSyncService
{
    public const CACHE_KEY_PREFIX = 'marketplace_exchange_rates:';

    public function __construct(
        private readonly ExchangeRateApiProvider $exchangeRateApi,
        private readonly FrankfurterExchangeRateProvider $frankfurter,
    ) {}

    public function sync(): ExchangeRateSnapshot
    {
        $baseCurrency = strtoupper((string) config('services.exchange_rates.base_currency', 'USD'));
        $currencyCodes = Currency::query()
            ->where('is_active', true)
            ->pluck('code')
            ->map(fn (string $code): string => strtoupper($code))
            ->push($baseCurrency)
            ->unique()
            ->values()
            ->all();

        foreach ($this->providers() as $name => $provider) {
            try {
                $snapshot = $provider->latest($baseCurrency, $currencyCodes);
                Cache::forever($this->cacheKey($baseCurrency), $snapshot->toArray());

                if ($name !== config('services.exchange_rates.provider')) {
                    Log::warning('Display exchange rates synchronized through the fallback provider.', [
                        'provider' => $name,
                        'base_currency' => $baseCurrency,
                    ]);
                }

                return $snapshot;
            } catch (Throwable $exception) {
                Log::warning('Display exchange-rate provider failed.', [
                    'provider' => $name,
                    'base_currency' => $baseCurrency,
                    'exception' => $exception::class,
                ]);
            }
        }

        throw new RuntimeException('All display exchange-rate providers failed. The previous cached rates were kept.');
    }

    public function current(): ?ExchangeRateSnapshot
    {
        $baseCurrency = strtoupper((string) config('services.exchange_rates.base_currency', 'USD'));
        $cached = Cache::get($this->cacheKey($baseCurrency));

        if (! is_array($cached)) {
            return null;
        }

        try {
            return ExchangeRateSnapshot::fromArray($cached);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function cacheKey(string $baseCurrency): string
    {
        return self::CACHE_KEY_PREFIX.strtoupper($baseCurrency);
    }

    /** @return array<string, ExchangeRateProviderInterface> */
    private function providers(): array
    {
        $available = [
            'exchange_rate_api' => $this->exchangeRateApi,
            'frankfurter' => $this->frankfurter,
        ];
        $names = array_unique([
            (string) config('services.exchange_rates.provider', 'exchange_rate_api'),
            (string) config('services.exchange_rates.fallback_provider', 'frankfurter'),
        ]);
        $providers = [];

        foreach ($names as $name) {
            if (isset($available[$name])) {
                $providers[$name] = $available[$name];
            }
        }

        if ($providers === []) {
            throw new RuntimeException('No supported display exchange-rate provider is configured.');
        }

        return $providers;
    }
}
