<?php

namespace App\Modules\V1\Currencies\Infrastructure\ExchangeRates;

use App\Modules\V1\Currencies\Application\Contracts\ExchangeRateProviderInterface;
use App\Modules\V1\Currencies\Application\DTOs\ExchangeRateSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FrankfurterExchangeRateProvider implements ExchangeRateProviderInterface
{
    public function latest(string $baseCurrency, array $currencyCodes): ExchangeRateSnapshot
    {
        $baseCurrency = strtoupper($baseCurrency);
        $quotes = collect($currencyCodes)
            ->map(fn (string $code): string => strtoupper($code))
            ->reject(fn (string $code): bool => $code === $baseCurrency)
            ->unique()
            ->values();
        $baseUrl = rtrim((string) config('services.exchange_rates.frankfurter.base_url'), '/');
        $response = Http::acceptJson()
            ->connectTimeout((int) config('services.exchange_rates.connect_timeout_seconds', 5))
            ->timeout((int) config('services.exchange_rates.timeout_seconds', 10))
            ->retry(
                (int) config('services.exchange_rates.retry_attempts', 2),
                (int) config('services.exchange_rates.retry_delay_ms', 250),
                throw: false,
            )
            ->get("{$baseUrl}/rates", array_filter([
                'base' => $baseCurrency,
                'quotes' => $quotes->isEmpty() ? null : $quotes->implode(','),
            ]));

        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException("Frankfurter request failed with status {$response->status()}.");
        }

        $rates = [$baseCurrency => 1.0];
        $effectiveAt = null;
        foreach ($response->json() as $row) {
            if (! is_array($row)) {
                continue;
            }

            $quote = strtoupper((string) ($row['quote'] ?? ''));
            $rate = $row['rate'] ?? null;
            if ($quote !== '' && is_numeric($rate) && (float) $rate > 0) {
                $rates[$quote] = (float) $rate;
                $effectiveAt = max((string) ($row['date'] ?? ''), (string) $effectiveAt);
            }
        }

        foreach ($quotes as $quote) {
            if (! isset($rates[$quote])) {
                throw new RuntimeException("Frankfurter did not return a valid {$quote} rate.");
            }
        }

        return new ExchangeRateSnapshot(
            base: $baseCurrency,
            provider: 'frankfurter',
            effectiveAt: $effectiveAt !== null && $effectiveAt !== ''
                ? CarbonImmutable::parse($effectiveAt, 'UTC')->startOfDay()->toISOString()
                : now()->toISOString(),
            fetchedAt: now()->toISOString(),
            rates: $rates,
        );
    }
}
