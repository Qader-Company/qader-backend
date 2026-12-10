# 08 — Currency and Salary Conversion

## Goal

When a Talent enters current or expected salary, Qader stores the original amount and the selected currency. The application can then display an equivalent amount in any other supported currency using the latest available exchange rate.

The original salary must never be overwritten by a converted value.

## Supported Currencies

The initial supported salary currencies are:

| Code | Currency | Region |
| --- | --- | --- |
| `EGP` | Egyptian Pound | Egypt |
| `USD` | United States Dollar | International |
| `EUR` | Euro | Europe |
| `SAR` | Saudi Riyal | Saudi Arabia |
| `AED` | UAE Dirham | United Arab Emirates |
| `QAR` | Qatari Riyal | Qatar |
| `KWD` | Kuwaiti Dinar | Kuwait |
| `BHD` | Bahraini Dinar | Bahrain |
| `OMR` | Omani Rial | Oman |

The existing `currencies` table remains the source of truth. Only currencies with `is_active = true` are selectable. A future admin setting can enable or disable a supported currency without changing Talent salary records already stored in that currency.

## Salary Storage

Keep the original amount and currency together:

```text
talents.current_salary            decimal(12,2), nullable
talents.current_currency_id       foreign key, nullable
talents.expected_salary_min       decimal(12,2), nullable
talents.expected_salary_max       decimal(12,2), nullable
talents.expected_currency_id      foreign key, nullable
```

Rules:

- An amount without its currency is invalid.
- Minimum expected salary cannot exceed maximum expected salary.
- A current salary and expected salary may use different currencies.
- These values represent the Talent's submitted values and are never replaced by converted amounts.

## Exchange-Rate Model

Marketplace conversion is presentation-only. It stores one latest snapshot in Laravel Cache and does not add exchange-rate orquote tables.

- Base currency: `USD`.
- Primary provider: ExchangeRate-API.
- Fallback provider: Frankfurter.
- Cache key: `marketplace_exchange_rates:USD`.
- The snapshot is kept without automatic expiry and refreshed daily, so the last successful rates remain available during provider outages.
- Each stored rate means how many currency units equal one USD; USD is always `1`.

## Conversion Formula

With USD as the base currency:

```text
amount_in_usd = amount_in_source ÷ source.units_per_usd
amount_in_target = amount_in_usd × target.units_per_usd
```

The calculation affects the returned display value only and never changes stored Talent orHiring data.

## API Behavior

The API returns original values by default:

```json
{
  "expected_salary": {
    "min": "3000.00",
    "max": "4500.00",
    "currency": "USD"
  }
}
```

When the caller requests a supported target currency, the API may add a calculated display value and the rate timestamp:

```json
{
  "expected_salary": {
    "min": "3000.00",
    "max": "4500.00",
    "currency": "USD",
    "converted": {
      "currency": "EGP",
      "min": "150000.00",
      "max": "225000.00",
      "rate_effective_at": "2026-08-25T00:00:00Z"
    }
  }
}
```

Converted values are display values only. They are calculated at response time from the latest rate and must be labeled with the target currency and rate timestamp.

## Delivery Plan

1. Stage 1–3: keep salary and currency out of scope.
2. Stage 4: activate salary fields and seed supported currencies.
3. S04B: cache a daily USD-based snapshot and add optional Marketplace display conversion through `display_currency_id`.
4. Financial conversion remains outside this feature and must not reuse these indicative display rates as a settlement quote.
