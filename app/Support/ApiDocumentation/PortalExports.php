<?php

namespace App\Support\ApiDocumentation;

use Symfony\Component\Yaml\Yaml;

class PortalExports
{
    public static function write(array $paths): void
    {
        if (! empty($paths['openapi'])) {
            $spec = Yaml::parseFile($paths['openapi']);

            foreach (PortalRouteMatcher::PORTALS as $portal) {
                $export = $spec;
                $export['info']['title'] = 'Qader '.$portal.' API';
                $export['tags'] = array_values(array_filter($spec['tags'] ?? [], fn ($tag) => $tag['name'] === $portal));
                unset($export['components']['securitySchemes'], $export['security']);
                $export['paths'] = [];

                foreach ($spec['paths'] as $uri => $pathItem) {
                    $operations = [];

                    foreach (['get', 'post', 'put', 'patch', 'delete', 'options', 'head'] as $method) {
                        if (! isset($pathItem[$method])) {
                            continue;
                        }

                        $operation = $pathItem[$method];
                        $sharedAuth = self::isSharedAuthOperation($uri, $method);

                        if ($sharedAuth && ! in_array($portal, PortalRouteMatcher::AUTH_PORTALS, true)) {
                            continue;
                        }

                        if (! $sharedAuth && ! str_starts_with($operation['x-apidog-folder'] ?? '', $portal.'/')) {
                            continue;
                        }

                        if ($sharedAuth) {
                            $operation['tags'] = [$portal];
                            $operation['x-apidog-folder'] = $portal.'/auth';
                        }

                        $operation = self::withAuthenticationVariables($uri, $operation);
                        $operation = self::withStableRequestExamples($uri, $method, $operation);
                        $operation = self::withTalentOnboardingCvDocumentation($uri, $method, $operation);
                        $operation = self::withNamedResponseExamples($operation);

                        if (empty($operation['responses'])) {
                            $operation['responses'] = [
                                'default' => [
                                    'description' => 'Response depends on the operation outcome.',
                                ],
                            ];
                        }

                        $operations[$method] = $operation;
                    }

                    if ($operations) {
                        // Preserve path-level parameters and servers, but not other portals' operations.
                        $export['paths'][$uri] = array_diff_key($pathItem, array_flip(['get', 'post', 'put', 'patch', 'delete', 'options', 'head'])) + $operations;
                    }
                }

                file_put_contents(dirname($paths['openapi']).'/'.$portal.'.openapi.yaml', Yaml::dump($export, 20, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_OBJECT_AS_MAP));
            }
        }

        if (! empty($paths['postman'])) {
            $collection = json_decode(file_get_contents($paths['postman']), true, flags: JSON_THROW_ON_ERROR);
            $sharedAuthItems = [];

            foreach ($collection['item'] as $group) {
                foreach ($group['item'] as $module) {
                    foreach ($module['item'] ?? [] as $item) {
                        if (self::isSharedAuthItem($item)) {
                            $sharedAuthItems[] = $item;
                        }
                    }
                }
            }

            if ($sharedAuthItems) {
                foreach ($collection['item'] as &$group) {
                    foreach ($group['item'] as &$module) {
                        if ($group['name'] === 'talent' || $module['name'] !== 'auth') {
                            continue;
                        }

                        foreach ($sharedAuthItems as $sharedAuthItem) {
                            if (! array_filter(
                                $module['item'],
                                fn (array $item): bool => self::sameOperation($item, $sharedAuthItem)
                            )) {
                                $module['item'][] = $sharedAuthItem;
                            }
                        }
                    }
                    unset($module);
                }
                unset($group);
            }

            self::normalizePostmanExamples($collection);
            self::normalizePostmanAuthentication($collection);

            file_put_contents($paths['postman'], json_encode($collection, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }
    }

    private static function withAuthenticationVariables(string $uri, array $operation): array
    {
        $operation['parameters'] ??= [];
        self::upsertOpenApiHeader($operation['parameters'], 'Accept', 'application/json');
        self::upsertOpenApiHeader($operation['parameters'], 'Accept-Language', 'en');
        self::upsertOpenApiHeader($operation['parameters'], 'X-Authorization', '{{api_key}}');

        $tokenVariable = self::tokenVariableFor($uri, $operation);

        if ($tokenVariable === null) {
            $operation['security'] = [];

            return $operation;
        }

        // OpenAPI security schemes intentionally do not carry credential values.
        // Apidog therefore replaces every imported Bearer value with its own
        // {{bearerToken}} variable. Keep auth explicit per operation so the
        // imported request uses the correct Qader token variable.
        $operation['security'] = [];
        $authorization = 'Bearer {{'.$tokenVariable.'}}';
        $operation['parameters'][] = [
            'in' => 'header',
            'name' => 'Authorization',
            'description' => 'Bearer token populated from the Apidog '.$tokenVariable.' variable.',
            'required' => true,
            'example' => $authorization,
            'schema' => [
                'type' => 'string',
                'example' => $authorization,
            ],
        ];

        return $operation;
    }

    private static function upsertOpenApiHeader(array &$parameters, string $name, string $value): void
    {
        foreach ($parameters as &$parameter) {
            if (($parameter['in'] ?? null) !== 'header' || strcasecmp($parameter['name'] ?? '', $name) !== 0) {
                continue;
            }

            $parameter['required'] = true;
            $parameter['example'] = $value;
            $parameter['schema'] = [
                'type' => 'string',
                'example' => $value,
            ];

            return;
        }
        unset($parameter);

        $parameters[] = [
            'in' => 'header',
            'name' => $name,
            'required' => true,
            'example' => $value,
            'schema' => [
                'type' => 'string',
                'example' => $value,
            ],
        ];
    }

    private static function tokenVariableFor(string $uri, array $operation): ?string
    {
        if (($operation['security'] ?? null) === []) {
            return null;
        }

        return match (true) {
            str_ends_with($uri, '/email-verification') => 'verification_token',
            str_ends_with($uri, '/refresh') => 'refresh_token',
            str_ends_with($uri, '/reset-password') => 'reset_password_token',
            default => 'access_token',
        };
    }

    private static function isSharedAuthOperation(string $uri, string $method): bool
    {
        return ($uri === '/api/v1/auth/logout' && $method === 'delete')
            || ($uri === '/api/v1/auth/me' && $method === 'get');
    }

    private static function isSharedAuthItem(array $item): bool
    {
        $path = $item['request']['url']['path'] ?? '';
        $path = is_array($path) ? implode('/', $path) : $path;
        $method = $item['request']['method'] ?? '';

        return self::isSharedAuthOperation('/'.ltrim($path, '/'), strtolower($method));
    }

    private static function sameOperation(array $first, array $second): bool
    {
        $firstPath = $first['request']['url']['path'] ?? '';
        $secondPath = $second['request']['url']['path'] ?? '';

        return ($first['request']['method'] ?? null) === ($second['request']['method'] ?? null)
            && $firstPath === $secondPath;
    }

    private static function withStableRequestExamples(string $uri, string $method, array $operation): array
    {
        if (
            $method === 'post'
            && preg_match('~^/api/v1/public/jobs/\{[^}]+\}/submissions$~', $uri) === 1
            && isset($operation['requestBody']['content']['multipart/form-data'])
        ) {
            $content = &$operation['requestBody']['content']['multipart/form-data'];
            $answers = [
                'years_of_experience' => '3_to_5',
                'notice_period_days' => '30 days',
                'skill_ids' => [1, 2],
                'industry_ids' => [1, 2],
                'expected_salary' => [
                    'amount' => 25000,
                    'currency_id' => 1,
                ],
            ];
            $identity = [
                'applicant_name' => 'Ahmed Hassan',
                'email' => 'ahmed.hassan@example.com',
                'phone_country_code' => '+20',
                'phone_number' => '1012345678',
                'consent' => true,
                'idempotency_key' => '550e8400-e29b-41d4-a716-446655440000',
            ];

            unset($content['example']);
            $content['examples'] = [
                'form_data' => [
                    'summary' => 'Multipart form-data using Laravel bracket notation for answers',
                    'value' => $identity + [
                        'cv' => '(binary file: PDF, DOC, or DOCX)',
                        'answers[years_of_experience]' => '3_to_5',
                        'answers[notice_period_days]' => '30 days',
                        'answers[skill_ids][0]' => 1,
                        'answers[skill_ids][1]' => 2,
                        'answers[industry_ids][0]' => 1,
                        'answers[industry_ids][1]' => 2,
                        'answers[expected_salary][amount]' => 25000,
                        'answers[expected_salary][currency_id]' => 1,
                    ],
                ],
                'json_structure' => [
                    'summary' => 'JSON structure reference; the actual request remains multipart because cv is a file',
                    'value' => $identity + [
                        'cv' => '(binary file uploaded through multipart/form-data)',
                        'answers' => $answers,
                    ],
                ],
            ];
        }

        if (str_contains($uri, '/hiring-') && isset($operation['requestBody']['content']['application/json']['schema']['properties'])) {
            $content = &$operation['requestBody']['content']['application/json'];
            $overrides = [
                'salary_amount' => 6500,
                'currency_id' => 1,
                'work_type' => 'full_time',
                'work_mode' => 'hybrid',
                'work_start_day' => 'sunday',
                'work_end_day' => 'thursday',
                'hybrid_work_days' => ['thursday'],
                'work_hours' => 8,
                'notice_period_days' => 30,
                'work_location' => 'Cairo, Egypt',
                'starts_at' => '2026-11-10T12:00:00+02:00',
                'meeting_url' => 'https://meet.google.com/abc-defg-hij',
                'response' => 'accepted',
                'party' => 'talent',
                'decision' => str_contains($uri, '/offers/respond-on-behalf') ? 'accepted' : 'proceed',
                'reason' => 'The proposed time is not suitable. Please schedule another time.',
            ];
            $example = [];
            foreach ($content['schema']['properties'] as $name => &$property) {
                if (array_key_exists($name, $overrides)) {
                    $property['example'] = $overrides[$name];
                }
                if (array_key_exists('example', $property)) {
                    $example[$name] = $property['example'];
                }
            }
            unset($property);
            if ($example !== []) {
                $content['example'] = $example;
            }
        }

        if ($uri !== '/api/v1/admin/talent-applications/{application}/reject' || $method !== 'post') {
            return $operation;
        }

        $content = &$operation['requestBody']['content']['application/json'];
        $allowedAfterPeriod = [
            'reapply_policy' => 'allowed_after_period',
            'reapply_after_months' => 6,
        ];
        $blacklisted = [
            'reapply_policy' => 'blacklisted',
            'blacklist_reason' => 'Repeated submission of invalid information.',
        ];
        unset($content['example']);
        $content['schema']['example'] = $allowedAfterPeriod;
        $content['examples'] = [
            'allowed_after_period' => [
                'summary' => 'Allow another application after a waiting period',
                'value' => $allowedAfterPeriod,
            ],
            'blacklisted' => [
                'summary' => 'Prevent the talent from applying again',
                'value' => $blacklisted,
            ],
        ];

        return $operation;
    }

    /**
     * Scribe exports several @response scenarios with the same status code as a `oneOf` schema,
     * which Apidog shows as schema variants instead of readable examples. Convert them into
     * named OpenAPI `examples` (one per scenario) and keep the richest variant as the schema.
     */
    private static function withNamedResponseExamples(array $operation): array
    {
        foreach ($operation['responses'] ?? [] as $code => $response) {
            foreach ($response['content'] ?? [] as $contentType => $content) {
                $variants = $content['schema']['oneOf'] ?? null;

                if (! is_array($variants) || $variants === []) {
                    continue;
                }

                $examples = [];
                $schema = null;
                $schemaSize = -1;

                foreach ($variants as $index => $variant) {
                    $name = trim((string) ($variant['description'] ?? '')) ?: 'Example '.($index + 1);
                    unset($variant['description']);

                    if (array_key_exists('example', $variant)) {
                        $examples[$name] = ['summary' => $name, 'value' => $variant['example']];
                    }

                    $size = strlen(json_encode($variant['example'] ?? $variant));
                    if ($size > $schemaSize) {
                        $schema = $variant;
                        $schemaSize = $size;
                    }
                }

                unset($schema['example']);
                $operation['responses'][$code]['content'][$contentType] = array_diff_key($content, ['schema' => true, 'example' => true])
                    + ['schema' => $schema, 'examples' => $examples];

                if (($response['description'] ?? '') === '') {
                    $operation['responses'][$code]['description'] = implode(' | ', array_keys($examples));
                }
            }
        }

        return $operation;
    }

    private static function withTalentOnboardingCvDocumentation(
        string $uri,
        string $method,
        array $operation,
    ): array {
        if ($uri === '/api/v1/talent/onboarding/personal-information' && $method === 'post') {
            foreach (array_keys($operation['requestBody']['content'] ?? []) as $contentType) {
                $content = &$operation['requestBody']['content'][$contentType];
                if (! isset($content['schema']['properties']['cv'])) {
                    unset($content);

                    continue;
                }

                $content['schema']['properties']['cv']['description'] = 'Required only when the talent has no saved CV. Omit it to keep the existing CV, or upload a new file to replace it.';
                $content['schema']['required'] = array_values(array_filter(
                    $content['schema']['required'] ?? [],
                    static fn (string $field): bool => $field !== 'cv',
                ));
                unset($content);
            }
        }

        if ($uri === '/api/v1/talent/onboarding' && $method === 'get') {
            $operation['responses']['200'] = [
                'description' => 'Onboarding state including the saved CV metadata.',
                'content' => [
                    'application/json' => [
                        'example' => [
                            'success' => true,
                            'data' => [
                                'talent_id' => 1,
                                'current_step' => 'skills-and-experiences',
                                'required_steps_completed' => false,
                                'completion_percentage' => 33,
                                'steps' => [[
                                    'key' => 'personal-information',
                                    'route_name' => 'personal-information',
                                    'required' => true,
                                    'status' => 'completed',
                                    'status_label' => 'Completed',
                                    'visible_fields' => ['professional_field_id', 'full_name', 'cv'],
                                    'required_fields' => ['professional_field_id', 'full_name', 'cv'],
                                    'conditional_required_fields' => [],
                                    'missing_fields' => [],
                                    'data' => [
                                        'professional_field' => [
                                            'id' => 1,
                                            'name' => 'Software Development',
                                        ],
                                        'full_name' => 'Ahmed Hassan',
                                        'email' => 'ahmed@example.com',
                                        'cv' => [
                                            'id' => 15,
                                            'name' => 'ahmed-resume',
                                            'file_name' => 'ahmed-resume.pdf',
                                            'mime_type' => 'application/pdf',
                                            'size' => 245760,
                                            'download_url' => 'http://localhost:8000/api/v1/talent/profile/media/15/download',
                                        ],
                                    ],
                                ]],
                            ],
                        ],
                    ],
                ],
            ];
        }

        return $operation;
    }

    private static function normalizePostmanExamples(array &$collection): void
    {
        foreach ($collection['item'] as &$group) {
            if (! isset($group['item'])) {
                continue;
            }

            foreach ($group['item'] as &$module) {
                if (! isset($module['item'])) {
                    continue;
                }

                foreach ($module['item'] as &$item) {
                    $path = $item['request']['url']['path'] ?? [];
                    $path = is_array($path) ? '/'.implode('/', $path) : '/'.ltrim($path, '/');

                    if (
                        in_array($path, [
                            '/api/v1/admin/talent-applications/{application}/reject',
                            '/api/v1/admin/talent-applications/:application/reject',
                        ], true)
                        && ($item['request']['method'] ?? '') === 'POST'
                    ) {
                        $item['request']['body']['raw'] = json_encode([
                            'reapply_policy' => 'allowed_after_period',
                            'reapply_after_months' => 6,
                        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    }
                }
                unset($item);
            }
            unset($module);
        }
        unset($group);
    }

    private static function normalizePostmanAuthentication(array &$collection): void
    {
        $variables = [
            'api_key' => '',
            'access_token' => '',
            'verification_token' => '',
            'refresh_token' => '',
            'reset_password_token' => '',
        ];
        $existingVariables = array_column($collection['variable'] ?? [], 'key');

        foreach ($variables as $variable => $value) {
            if (! in_array($variable, $existingVariables, true)) {
                $collection['variable'][] = [
                    'key' => $variable,
                    'value' => $value,
                    'type' => 'string',
                ];
            }
        }

        self::walkPostmanItems($collection['item']);
    }

    private static function walkPostmanItems(array &$items): void
    {
        foreach ($items as &$item) {
            if (isset($item['item'])) {
                self::walkPostmanItems($item['item']);

                continue;
            }

            $request = &$item['request'];
            $path = $request['url']['path'] ?? [];
            $uri = is_array($path) ? '/'.implode('/', $path) : '/'.ltrim($path, '/');

            foreach ($request['header'] ?? [] as &$header) {
                if (strcasecmp($header['key'] ?? '', 'X-Authorization') === 0) {
                    $header['value'] = '{{api_key}}';
                }
            }
            unset($header);

            self::upsertPostmanHeader($request, 'Accept', 'application/json');
            self::upsertPostmanHeader($request, 'Accept-Language', 'en');

            $tokenVariable = self::postmanTokenVariableFor($uri, $request);
            $request['auth'] = $tokenVariable === null
                ? ['type' => 'noauth']
                : [
                    'type' => 'bearer',
                    'bearer' => [[
                        'key' => 'token',
                        'value' => '{{'.$tokenVariable.'}}',
                        'type' => 'string',
                    ]],
                ];
        }
        unset($item);
    }

    private static function upsertPostmanHeader(array &$request, string $key, string $value): void
    {
        $request['header'] ??= [];

        foreach ($request['header'] as &$header) {
            if (strcasecmp($header['key'] ?? '', $key) !== 0) {
                continue;
            }

            $header['value'] = $value;
            $header['type'] = 'text';
            unset($header['disabled']);

            return;
        }
        unset($header);

        $request['header'][] = [
            'key' => $key,
            'value' => $value,
            'type' => 'text',
        ];
    }

    private static function postmanTokenVariableFor(string $uri, array $request): ?string
    {
        if (($request['auth']['type'] ?? null) === 'noauth') {
            return null;
        }

        return match (true) {
            str_ends_with($uri, '/email-verification') => 'verification_token',
            str_ends_with($uri, '/refresh') => 'refresh_token',
            str_ends_with($uri, '/reset-password') => 'reset_password_token',
            default => 'access_token',
        };
    }
}
