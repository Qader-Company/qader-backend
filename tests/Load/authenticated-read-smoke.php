<?php

declare(strict_types=1);

use Ejarnutowski\LaravelApiKey\Models\ApiKey;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require_once dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing')) {
    fwrite(STDERR, "Authenticated smoke requires an isolated testing environment.\n");
    exit(2);
}

$baseUrl = rtrim((string) ($_SERVER['SMOKE_BASE_URL'] ?? 'http://127.0.0.1:8081'), '/');
if (! str_starts_with($baseUrl, 'http://127.0.0.1:')) {
    fwrite(STDERR, "Authenticated smoke is restricted to the isolated local test server.\n");
    exit(2);
}

$apiKey = (string) ApiKey::query()->where('active', true)->value('key');
if ($apiKey === '') {
    $record = new ApiKey;
    $record->forceFill([
        'name' => 'isolated-authenticated-smoke',
        'key' => ApiKey::generate(),
        'active' => true,
    ]);
    $record->saveQuietly();
    $apiKey = (string) $record->key;
}

$password = (string) config('demo_accounts.password');
$requests = max(1, min(5, (int) ($_SERVER['SMOKE_REQUESTS'] ?? 5)));
$concurrency = max(1, min(2, $requests, (int) ($_SERVER['SMOKE_CONCURRENCY'] ?? 2)));
$baseHeaders = [
    'Accept: application/json',
    'Accept-Language: en',
    "X-Authorization: {$apiKey}",
];
$tokens = [];

foreach (['talent', 'client', 'admin'] as $portal) {
    $login = requestJson(
        "{$baseUrl}/api/v1/auth/{$portal}/login",
        $baseHeaders,
        ['email' => config("demo_accounts.accounts.{$portal}.email"), 'password' => $password],
    );
    $tokens[$portal] = (string) data_get($login, 'data.access_token.token');
    if ($tokens[$portal] === '') {
        fwrite(STDERR, "Could not issue the {$portal} access token.\n");
        exit(1);
    }
}

$scenarios = [
    ['talent login', 'POST', '/api/v1/auth/talent/login', $baseHeaders, loginBody('talent', $password)],
    ['client login', 'POST', '/api/v1/auth/client/login', $baseHeaders, loginBody('client', $password)],
    ['admin login', 'POST', '/api/v1/auth/admin/login', $baseHeaders, loginBody('admin', $password)],
    ['talent me', 'GET', '/api/v1/auth/me', bearerHeaders($baseHeaders, $tokens['talent']), null],
    ['talent profile', 'GET', '/api/v1/talent/profile', bearerHeaders($baseHeaders, $tokens['talent']), null],
    ['talent offer options', 'GET', '/api/v1/talent/hiring-offers/options', bearerHeaders($baseHeaders, $tokens['talent']), null],
    ['talent offers', 'GET', '/api/v1/talent/hiring-offers', bearerHeaders($baseHeaders, $tokens['talent']), null],
    ['client me', 'GET', '/api/v1/auth/me', bearerHeaders($baseHeaders, $tokens['client']), null],
    ['client workspace options', 'GET', '/api/v1/client/workspaces/options', bearerHeaders($baseHeaders, $tokens['client']), null],
    ['client workspaces', 'GET', '/api/v1/client/workspaces', bearerHeaders($baseHeaders, $tokens['client']), null],
    ['admin me', 'GET', '/api/v1/auth/me', bearerHeaders($baseHeaders, $tokens['admin']), null],
    ['admin dashboard options', 'GET', '/api/v1/admin/dashboard/options', bearerHeaders($baseHeaders, $tokens['admin']), null],
    ['admin dashboard', 'GET', '/api/v1/admin/dashboard?period=month', bearerHeaders($baseHeaders, $tokens['admin']), null],
];

printf("Isolated authenticated smoke: %d requests/scenario, concurrency %d\n\n", $requests, $concurrency);
printf("%-30s %7s %9s %9s %9s %8s\n", 'Scenario', 'OK', 'Avg ms', 'P95 ms', 'Max ms', 'Errors');

$hasFailures = false;
foreach ($scenarios as [$name, $method, $path, $headers, $body]) {
    $scenarioRequests = $method === 'POST' ? min(3, $requests) : $requests;
    $result = benchmark("{$baseUrl}{$path}", $method, $headers, $body, $scenarioRequests, min($concurrency, $scenarioRequests));
    printf(
        "%-30s %7d %9.1f %9.1f %9.1f %8d\n",
        $name,
        $result['successful'],
        $result['average_ms'],
        $result['p95_ms'],
        $result['max_ms'],
        $result['errors'],
    );
    $hasFailures = $hasFailures || $result['errors'] > 0;
}

exit($hasFailures ? 1 : 0);

/** @return array{email: mixed, password: string} */
function loginBody(string $portal, string $password): array
{
    return ['email' => config("demo_accounts.accounts.{$portal}.email"), 'password' => $password];
}

/** @param array<int, string> $headers
 * @return array<int, string>
 */
function bearerHeaders(array $headers, string $token): array
{
    return [...$headers, "Authorization: Bearer {$token}"];
}

/** @param array<int, string> $headers
 * @param  array<string, mixed>  $body
 * @return array<string, mixed>
 */
function requestJson(string $url, array $headers, array $body): array
{
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [...$headers, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);

    if (! is_string($response) || $status < 200 || $status >= 300) {
        fwrite(STDERR, "Authentication request failed with HTTP {$status}.\n");
        exit(1);
    }

    try {
        return json_decode($response, true, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        $warning = strstr($response, '{', true);
        $warning = trim(strip_tags(html_entity_decode(is_string($warning) ? $warning : '')));
        fwrite(STDERR, 'Authentication response was not valid JSON'.($warning !== '' ? ": {$warning}" : '').".\n");
        exit(1);
    }
}

/**
 * @param  array<int, string>  $headers
 * @param  array<string, mixed>|null  $body
 * @return array{successful: int, errors: int, average_ms: float, p95_ms: float, max_ms: float}
 */
function benchmark(
    string $url,
    string $method,
    array $headers,
    ?array $body,
    int $requests,
    int $concurrency,
): array {
    $multi = curl_multi_init();
    $nextRequest = 0;
    $running = 0;
    $startedAt = [];
    $durations = [];
    $successful = 0;
    $errors = 0;

    $enqueue = function () use ($multi, $url, $method, $headers, $body, &$nextRequest, &$startedAt): void {
        $handle = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 15,
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_HTTPHEADER] = [...$headers, 'Content-Type: application/json'];
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
        }
        curl_setopt_array($handle, $options);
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
