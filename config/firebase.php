<?php

return [
    'credentials' => env('FIREBASE_CREDENTIALS'),
    'timeout' => (int) env('FIREBASE_TIMEOUT', 10),
    'connect_timeout' => (int) env('FIREBASE_CONNECT_TIMEOUT', 5),
    'retry_attempts' => (int) env('FIREBASE_RETRY_ATTEMPTS', 3),
    'retry_delay_ms' => (int) env('FIREBASE_RETRY_DELAY_MS', 250),
];
