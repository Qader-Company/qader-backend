<?php

namespace App\Modules\V1\Payments\Infrastructure\Gateways;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class KashierWebhookSignatureVerifier
{
    private const REQUIRED_SIGNED_KEYS = [
        'amount',
        'currency',
        'merchantOrderId',
        'status',
        'transactionId',
    ];

    /** @return array<string, mixed> */
    public function verify(Request $request): array
    {
        $payload = $request->json()->all();
        $data = $payload['data'] ?? null;
        $signatureKeys = is_array($data) ? ($data['signatureKeys'] ?? null) : null;
        $providedSignature = trim((string) $request->header('x-kashier-signature'));

        if (! is_array($data) || ! is_array($signatureKeys) || $signatureKeys === []) {
            throw ValidationException::withMessages([
                'payload' => [__('payments.invalid_webhook_payload')],
            ]);
        }

        if ($providedSignature === '' || preg_match('/^[a-f0-9]{64}$/i', $providedSignature) !== 1) {
            throw new AccessDeniedHttpException(__('payments.invalid_webhook_signature'));
        }

        $signedData = [];
        $keys = array_values(array_unique($signatureKeys));
        sort($keys, SORT_STRING);

        if (array_diff(self::REQUIRED_SIGNED_KEYS, $keys) !== []) {
            throw new AccessDeniedHttpException(__('payments.invalid_webhook_signature'));
        }

        foreach ($keys as $key) {
            if (! is_string($key) || $key === '' || ! array_key_exists($key, $data) || ! is_scalar($data[$key])) {
                throw ValidationException::withMessages([
                    'payload' => [__('payments.invalid_webhook_payload')],
                ]);
            }

            $signedData[$key] = $data[$key];
        }

        $apiKey = (string) config('payments.gateways.kashier.payment_api_key');
        if ($apiKey === '') {
            throw new AccessDeniedHttpException(__('payments.invalid_webhook_signature'));
        }

        $query = http_build_query($signedData, '', '&', PHP_QUERY_RFC3986);
        $expectedSignature = hash_hmac('sha256', $query, $apiKey);

        if (! hash_equals(strtolower($expectedSignature), strtolower($providedSignature))) {
            throw new AccessDeniedHttpException(__('payments.invalid_webhook_signature'));
        }

        return $payload;
    }
}
