<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'calendar' => [
            'credentials' => env('GOOGLE_CALENDAR_CREDENTIALS', env('FIREBASE_CREDENTIALS')),
            'id' => env('GOOGLE_CALENDAR_ID'),
            'subject' => env('GOOGLE_CALENDAR_SUBJECT'),
        ],
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'resume_parser' => [
            'model' => env('GEMINI_RESUME_PARSER_MODEL', 'gemini-3.8-flash'),
            'base_url' => env('GEMINI_RESUME_PARSER_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
            'timeout' => (int) env('GEMINI_RESUME_PARSER_TIMEOUT', 90),
            'retry_attempts' => (int) env('GEMINI_RESUME_PARSER_RETRY_ATTEMPTS', 3),
            'retry_delay_ms' => (int) env('GEMINI_RESUME_PARSER_RETRY_DELAY_MS', 250),
        ],
    ],

    'exchange_rates' => [
        'provider' => env('EXCHANGE_RATE_PROVIDER', 'exchange_rate_api'),
        'fallback_provider' => env('EXCHANGE_RATE_FALLBACK_PROVIDER', 'frankfurter'),
        'base_currency' => env('EXCHANGE_RATE_BASE_CURRENCY', 'USD'),
        'connect_timeout_seconds' => (int) env('EXCHANGE_RATE_CONNECT_TIMEOUT_SECONDS', 5),
        'timeout_seconds' => (int) env('EXCHANGE_RATE_TIMEOUT_SECONDS', 10),
        'retry_attempts' => (int) env('EXCHANGE_RATE_RETRY_ATTEMPTS', 2),
        'retry_delay_ms' => (int) env('EXCHANGE_RATE_RETRY_DELAY_MS', 250),
        'exchange_rate_api' => [
            'api_key' => env('EXCHANGE_RATE_API_KEY'),
            'base_url' => env('EXCHANGE_RATE_API_BASE_URL', 'https://v6.exchangerate-api.com/v6'),
        ],
        'frankfurter' => [
            'base_url' => env('FRANKFURTER_BASE_URL', 'https://api.frankfurter.dev/v2'),
        ],
    ],

];
