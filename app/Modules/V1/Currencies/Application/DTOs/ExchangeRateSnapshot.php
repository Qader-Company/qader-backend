<?php

namespace App\Modules\V1\Currencies\Application\DTOs;

use InvalidArgumentException;

final readonly class ExchangeRateSnapshot
{
    /**
     * @param  array<string, float>  $rates  Number of currency units per one base-currency unit.
     */
    public function __construct(
        public string $base,
        public string $provider,
        public string $effectiveAt,
        public string $fetchedAt,
        public array $rates,
    ) {
        if (($rates[$base] ?? null) !== 1.0) {
            throw new InvalidArgumentException('The base currency rate must equal one.');
        }
    }

    public function rate(string $currency): ?float
    {
        $rate = $this->rates[strtoupper($currency)] ?? null;

        return is_numeric($rate) && (float) $rate > 0 ? (float) $rate : null;
    }

    /** @return array{base: string, provider: string, effective_at: string, fetched_at: string, rates: array<string, float>} */
    public function toArray(): array
    {
        return [
            'base' => $this->base,
            'provider' => $this->provider,
            'effective_at' => $this->effectiveAt,
            'fetched_at' => $this->fetchedAt,
            'rates' => $this->rates,
        ];
    }

    public static function fromArray(array $data): self
    {
        return new self(
            base: strtoupper((string) $data['base']),
            provider: (string) $data['provider'],
            effectiveAt: (string) $data['effective_at'],
            fetchedAt: (string) $data['fetched_at'],
            rates: collect($data['rates'] ?? [])
                ->mapWithKeys(fn (mixed $rate, mixed $code): array => [strtoupper((string) $code) => (float) $rate])
                ->all(),
        );
    }
}
