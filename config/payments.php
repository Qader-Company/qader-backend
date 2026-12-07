<?php

use App\Modules\V1\Payments\Infrastructure\Gateways\FakePaymentGateway;
use App\Modules\V1\Payments\Infrastructure\Gateways\KashierPaymentGateway;

return [
    'default' => env('PAYMENT_GATEWAY'),

    'gateways' => [
        'fake' => [
            'driver' => FakePaymentGateway::class,
            'webhook_secret' => env('PAYMENT_FAKE_WEBHOOK_SECRET', 'local-payment-webhook-secret'),
        ],
        'kashier' => [
            'driver' => KashierPaymentGateway::class,
            'mode' => env('KASHIER_MODE', 'test'),
            'merchant_id' => env('KASHIER_MERCHANT_ID'),
            'payment_api_key' => env('KASHIER_PAYMENT_API_KEY'),
            'secret_key' => env('KASHIER_SECRET_KEY'),
            'redirect_url' => env('KASHIER_REDIRECT_URL'),
            'allowed_methods' => env('KASHIER_ALLOWED_METHODS', 'card,wallet'),
            'session_ttl_minutes' => (int) env('KASHIER_SESSION_TTL_MINUTES', 30),
            'max_failure_attempts' => (int) env('KASHIER_MAX_FAILURE_ATTEMPTS', 3),
            'connect_timeout_seconds' => (int) env('KASHIER_CONNECT_TIMEOUT_SECONDS', 5),
            'timeout_seconds' => (int) env('KASHIER_TIMEOUT_SECONDS', 15),
            'test_base_url' => 'https://test-api.kashier.io',
            'live_base_url' => 'https://api.kashier.io',
        ],
    ],

    'webhook' => [
        'max_attempts_per_minute' => (int) env('PAYMENT_WEBHOOK_RATE_LIMIT', 120),
    ],

    'currency_exponents' => [
        'EGP' => 2,
        'SAR' => 2,
        'USD' => 2,
        'AED' => 2,
        'KWD' => 3,
        'JPY' => 0,
    ],
];
