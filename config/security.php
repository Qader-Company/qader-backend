<?php

return [
    'api_key_access_log' => [
        'enabled' => env('API_KEY_ACCESS_LOG_ENABLED', true),
        'retention_days' => (int) env('API_KEY_ACCESS_LOG_RETENTION_DAYS', 30),
    ],
];
