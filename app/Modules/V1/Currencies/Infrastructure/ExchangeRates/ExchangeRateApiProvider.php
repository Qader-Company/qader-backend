<?php

namespace App\Modules\V1\Currencies\Infrastructure\ExchangeRates;

use App\Modules\V1\Currencies\Application\Contracts\ExchangeRateProviderInterface;
use App\Modules\V1\Currencies\Application\DTOs\ExchangeRateSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ExchangeRateApiProvider implements ExchangeRateProviderInterface
{
    public function latest(string $baseCurrency, array $currencyCodes): ExchangeRateSnapshot
    {
        $apiKey = (string) config('services.exchange_rates.exchange_rate_api.api_key');
        if ($apiKey === '') {
            throw new RuntimeException('ExchangeRate-API key is not configured.');
        }

        $baseCurrency = strtoupper($baseCurrency);
        $baseUrl = rtrim((string) config('services.exchange_rates.exchange_rate_api.base_url'), '/');
        $response = Http::acceptJson()
            ->connectTimeout((int) config('services.exchange_rates.connect_timeout_seconds', 5))
            ->timeout((int) config('services.exchange_rates.timeout_seconds', 10))
            ->retry(
                (int) config('services.exchange_rates.retry_attempts', 2),
                (int) config('services.exchange_rates.retry_delay_ms', 250),
                throw: false,
            )
            ->get("{$baseUrl}/{$apiKey}/latest/{$baseCurrency}");

        if (! $response->successful() || $response->json('result') !== 'success') {
            throw new RuntimeException("ExchangeRate-API request failed with status {$response->status()}.");
        }

        $rates = $this->normalizeRates($response->json('conversion_rates', []), $currencyCodes, $baseCurrency);
        $effectiveAt = CarbonImmutable::createFromTimestampUTC(
            (int) ($response->json('time_last_update_unix') ?: now()->timestamp),
        );

        return new ExchangeRateSnapshot(
            base: $baseCurrency,
            provider: 'exchange_rate_api',
            effectiveAt: $effectiveAt->toISOString(),
            fetchedAt: now()->toISOString(),
            rates: $rates,
        );
    }

    /** @return array<string, float> */
    private function normalizeRates(array $providerRates, array $currencyCodes, string $baseCurrency): array
    {
        $rates = [$baseCurrency => 1.0];

        foreach (array_unique($currencyCodes) as $currencyCode) {
            $currencyCode = strtoupper($currencyCode);
            $rate = $providerRates[$currencyCode] ?? null;
            if (! is_numeric($rate) || (float) $rate <= 0) {
                throw new RuntimeException("ExchangeRate-API did not return a valid {$currencyCode} rate.");
            }

            $rates[$currencyCode] = (float) $rate;
        }

        return $rates;
    }
}
