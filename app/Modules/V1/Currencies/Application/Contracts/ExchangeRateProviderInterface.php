<?php

namespace App\Modules\V1\Currencies\Application\Contracts;

use App\Modules\V1\Currencies\Application\DTOs\ExchangeRateSnapshot;

interface ExchangeRateProviderInterface
{
    /** @param array<int, string> $currencyCodes */
    public function latest(string $baseCurrency, array $currencyCodes): ExchangeRateSnapshot;
}
