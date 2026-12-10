<?php

namespace App\Modules\V1\Currencies\Application\Services;

use App\Modules\V1\Currencies\Domain\Models\Currency;

class DisplayCurrencyConverter
{
    public function __construct(private readonly DisplayExchangeRateSyncService $rates) {}

    /**
     * @return array{display: array{minimum: ?float, maximum: ?float, currency: Currency, rate_effective_at: ?string}|null, unavailable: bool}
     */
    public function convert(
        mixed $minimum,
        mixed $maximum,
        ?Currency $sourceCurrency,
        Currency $targetCurrency,
    ): array {
        if ($minimum === null && $maximum === null) {
            return ['display' => null, 'unavailable' => false];
        }

        if ($sourceCurrency === null) {
            return ['display' => null, 'unavailable' => true];
        }

        $sourceCode = strtoupper($sourceCurrency->code);
        $targetCode = strtoupper($targetCurrency->code);
        if ($sourceCode === $targetCode) {
            return [
                'display' => [
                    'minimum' => $minimum === null ? null : round((float) $minimum, 2),
                    'maximum' => $maximum === null ? null : round((float) $maximum, 2),
                    'currency' => $targetCurrency,
                    'rate_effective_at' => null,
                ],
                'unavailable' => false,
            ];
        }

        $snapshot = $this->rates->current();
        $sourceRate = $snapshot?->rate($sourceCode);
        $targetRate = $snapshot?->rate($targetCode);
        if ($snapshot === null || $sourceRate === null || $targetRate === null) {
            return ['display' => null, 'unavailable' => true];
        }

        $convert = fn (mixed $amount): ?float => $amount === null
            ? null
            : round(((float) $amount / $sourceRate) * $targetRate, 2);

        return [
            'display' => [
                'minimum' => $convert($minimum),
                'maximum' => $convert($maximum),
                'currency' => $targetCurrency,
                'rate_effective_at' => $snapshot->effectiveAt,
            ],
            'unavailable' => false,
        ];
    }
}
