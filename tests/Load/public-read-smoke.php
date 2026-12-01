<?php

declare(strict_types=1);

use Ejarnutowski\LaravelApiKey\Models\ApiKey;
use Ejarnutowski\LaravelApiKey\Models\ApiKeyAccessEvent;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require_once dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment(['local', 'testing'])) {
    fwrite(STDERR, "Smoke load is restricted to local/testing environments.\n");
    exit(2);
}

$baseUrl = rtrim((string) ($_SERVER['SMOKE_BASE_URL'] ?? 'http://nginx'), '/');
$isRemoteTest = $baseUrl === 'https://test.api.qadereg.com';
if (str_starts_with($baseUrl, 'http') && ! $isRemoteTest && ! str_contains($baseUrl, 'localhost') && ! str_contains($baseUrl, 'nginx')) {
    fwrite(STDERR, "Remote smoke is restricted to https://test.api.qadereg.com.\n");
    exit(2);
}

$providedApiKey = $isRemoteTest ? (string) ($_SERVER['SMOKE_API_KEY'] ?? '') : '';
if ($isRemoteTest && $providedApiKey === '') {
    fwrite(STDERR, "Set SMOKE_API_KEY in your shell before testing the remote environment.\n");
    exit(2);
}

$apiKeyRecord = null;
if ($providedApiKey !== '') {
    $apiKey = $providedApiKey;
} else {
    $apiKeyRecord = ApiKey::query()->where('active', true)->first();
    if ($apiKeyRecord === null) {
        $apiKeyRecord = new ApiKey;
        $apiKeyRecord->forceFill([
            'name' => 'local-smoke-'.Str::lower(Str::random(12)),
            'key' => ApiKey::generate(),
            'active' => true,
        ]);
        $apiKeyRecord->saveQuietly();

        register_shutdown_function(function () use ($apiKeyRecord): void {
            ApiKeyAccessEvent::query()->where('api_key_id', $apiKeyRecord->id)->delete();
            ApiKey::withoutEvents(fn (): bool => $apiKeyRecord->forceDelete());
        });
    }
    $apiKey = (string) $apiKeyRecord->key;
}

$defaultRequests = $isRemoteTest ? 5 : 20;
$defaultConcurrency = $isRemoteTest ? 2 : 5;
$requests = max(1, (int) ($_SERVER['SMOKE_REQUESTS'] ?? $defaultRequests));
$concurrency = max(1, min($requests, (int) ($_SERVER['SMOKE_CONCURRENCY'] ?? $defaultConcurrency)));
if ($isRemoteTest) {
    $requests = min($requests, 5);
    $concurrency = min($concurrency, 2);
}
$endpoints = [
    '/api/v1/public/website',
    '/api/v1/public/website/faqs',
    '/api/v1/public/website/partners',
    '/api/v1/public/website/testimonials',
    '/api/v1/public/website/talent-showcase',
    '/api/v1/public/jobs',
    '/api/v1/public/jobs/filters',
    '/api/v1/public/hiring-support-requests/countries',
];

printf("%s public-read smoke: %d requests/endpoint, concurrency %d\n\n", $isRemoteTest ? 'Testing' : 'Local', $requests, $concurrency);
printf("%-55s %7s %9s %9s %9s %8s\n", 'Endpoint', 'OK', 'Avg ms', 'P95 ms', 'Max ms', 'Errors');

$hasFailures = false;
foreach ($endpoints as $endpoint) {
    $result = benchmark("{$baseUrl}{$endpoint}", $apiKey, $requests, $concurrency);
    printf(
        "%-55s %7d %9.1f %9.1f %9.1f %8d\n",
        $endpoint,
        $result['successful'],
        $result['average_ms'],
        $result['p95_ms'],
        $result['max_ms'],
        $result['errors'],
    );
    $hasFailures = $hasFailures || $result['errors'] > 0;
}

exit($hasFailures ? 1 : 0);

/**
 * @return array{successful: int, errors: int, average_ms: float, p95_ms: float, max_ms: float}
 */
function benchmark(string $url, string $apiKey, int $requests, int $concurrency): array
{
    $multi = curl_multi_init();
    $nextRequest = 0;
    $running = 0;
    $startedAt = [];
    $durations = [];
    $successful = 0;
    $errors = 0;

    $enqueue = function () use ($multi, $url, $apiKey, &$nextRequest, &$startedAt): void {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Accept-Language: en',
                "X-Authorization: {$apiKey}",
            ],
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 15,
        ]);
        $startedAt[spl_object_id($handle)] = microtime(true);
        curl_multi_add_handle($multi, $handle);
        $nextRequest++;
    };

    while ($nextRequest < min($concurrency, $requests)) {
        $enqueue();
    }

    do {
        do {
            $status = curl_multi_exec($multi, $running);
        } while ($status === CURLM_CALL_MULTI_PERFORM);

        while ($completed = curl_multi_info_read($multi)) {
            $handle = $completed['handle'];
            $id = spl_object_id($handle);
            $durations[] = (microtime(true) - $startedAt[$id]) * 1000;
            $httpStatus = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if ($completed['result'] === CURLE_OK && $httpStatus >= 200 && $httpStatus < 300) {
                $successful++;
            } else {
                $errors++;
            }

            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
            unset($startedAt[$id]);

            if ($nextRequest < $requests) {
                $enqueue();
            }
        }

        if ($running > 0) {
            curl_multi_select($multi, 1.0);
        }
    } while (($successful + $errors) < $requests);

    curl_multi_close($multi);
    sort($durations);
    $p95Index = max(0, (int) ceil(count($durations) * 0.95) - 1);

    return [
        'successful' => $successful,
        'errors' => $errors,
        'average_ms' => $durations === [] ? 0.0 : array_sum($durations) / count($durations),
        'p95_ms' => $durations[$p95Index] ?? 0.0,
        'max_ms' => $durations === [] ? 0.0 : max($durations),
    ];
}
