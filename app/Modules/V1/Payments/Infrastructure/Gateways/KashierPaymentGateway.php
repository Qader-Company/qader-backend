<?php

namespace App\Modules\V1\Payments\Infrastructure\Gateways;

use App\Modules\V1\Payments\Application\Contracts\PaymentGatewayInterface;
use App\Modules\V1\Payments\Application\Data\CheckoutSessionData;
use App\Modules\V1\Payments\Application\Data\GatewayPaymentData;
use App\Modules\V1\Payments\Application\Data\PaymentWebhookData;
use App\Modules\V1\Payments\Application\Services\MinorAmountConverter;
use App\Modules\V1\Payments\Domain\Models\Payment;
use App\Modules\V1\Payments\Domain\Models\PaymentAttempt;
use App\Modules\V1\Payments\Domain\ValueObjects\CheckoutModeEnum;
use App\Modules\V1\Payments\Domain\ValueObjects\PaymentAttemptStatusEnum;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class KashierPaymentGateway implements PaymentGatewayInterface
{
    public function __construct(
        private readonly MinorAmountConverter $amounts,
        private readonly KashierWebhookSignatureVerifier $signatures,
    ) {}

    public function name(): string
    {
        return 'kashier';
    }

    public function createCheckout(PaymentAttempt $attempt): CheckoutSessionData
    {
        $attempt->loadMissing('payment.payer');
        $payment = $attempt->payment;
        $expiresAt = CarbonImmutable::now()->addMinutes($this->positiveIntegerConfig('session_ttl_minutes'));
        $payload = [
            'expireAt' => $expiresAt->toISOString(),
            'maxFailureAttempts' => $this->positiveIntegerConfig('max_failure_attempts'),
            'paymentType' => 'credit',
            'amount' => $this->majorAmount($payment->amount, $payment->currency),
            'currency' => strtoupper($payment->currency),
            'order' => $attempt->gateway_request_id,
            'merchantRedirect' => $this->redirectUrl($payment),
            'display' => app()->getLocale() === 'ar' ? 'ar' : 'en',
            'type' => 'one-time',
            'allowedMethods' => $this->requiredConfig('allowed_methods'),
            'merchantId' => $this->requiredConfig('merchant_id'),
            'failureRedirect' => false,
            'manualCapture' => false,
            'description' => $payment->service->value,
            'customer' => [
                'email' => $payment->payer->email,
                'reference' => (string) $payment->payer_user_id,
            ],
            'interactionSource' => 'ECOMMERCE',
            'enable3DS' => true,
            'metaData' => [
                'payment_reference' => $payment->reference,
                'service' => $payment->service->value,
            ],
        ];

        $response = $this->send(fn (PendingRequest $request): Response => $request
            ->withHeaders([
                'Authorization' => $this->requiredConfig('secret_key'),
                'api-key' => $this->requiredConfig('payment_api_key'),
            ])
            ->post($this->baseUrl().'/v3/payment/sessions', $payload));
        $data = $this->responseData($response);
        $sessionId = $this->firstString($data, ['_id', 'id', 'sessionId']);
        $sessionUrl = $this->firstString($data, ['sessionUrl', 'session_url', 'url']);

        if ($sessionId === null || $sessionUrl === null) {
            throw new ServiceUnavailableHttpException(null, __('payments.invalid_gateway_response'));
        }

        return new CheckoutSessionData(
            mode: CheckoutModeEnum::REDIRECT,
            providerReference: $sessionId,
            checkoutUrl: $sessionUrl,
            publicConfig: ['provider' => $this->name()],
            providerData: [
                'session_id' => $sessionId,
                'merchant_order_id' => $attempt->gateway_request_id,
            ],
            expiresAt: $expiresAt,
        );
    }

    public function parseWebhook(Request $request): PaymentWebhookData
    {
        $payload = $this->signatures->verify($request);
        $data = $payload['data'];
        $validator = validator($data, [
            'status' => ['required', 'string', 'in:SUCCESS,PENDING,FAILURE'],
            'amount' => ['required', 'numeric', 'min:0'],
            'currency' => ['required', 'string', 'size:3'],
            'merchantOrderId' => ['required', 'uuid'],
            'transactionId' => ['required', 'string', 'max:255'],
            'kashierOrderId' => ['nullable', 'string', 'max:255'],
            'method' => ['nullable', 'string', 'max:100'],
            'channel' => ['nullable', 'string', 'max:100'],
            'transactionResponseCode' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $validated = $validator->validate();
        } catch (ValidationException) {
            throw ValidationException::withMessages([
                'payload' => [__('payments.invalid_webhook_payload')],
            ]);
        }

        $status = $this->mapStatus($validated['status']);
        $eventType = is_string($payload['event'] ?? null) ? $payload['event'] : 'payment.update';
        $providerData = Arr::only($validated, [
            'transactionId',
            'kashierOrderId',
            'method',
            'channel',
            'transactionResponseCode',
        ]);

        return new PaymentWebhookData(
            eventId: $validated['transactionId'].':'.strtolower($validated['status']),
            eventType: $eventType,
            status: $status,
            amountMinor: $this->amounts->toMinor((string) $validated['amount'], $validated['currency']),
            currency: strtoupper($validated['currency']),
            payload: [
                'event' => $eventType,
                'data' => array_merge($providerData, [
                    'status' => $validated['status'],
                    'amount' => (string) $validated['amount'],
                    'currency' => strtoupper($validated['currency']),
                    'merchantOrderId' => $validated['merchantOrderId'],
                ]),
            ],
            gatewayRequestId: $validated['merchantOrderId'],
            providerData: $providerData,
        );
    }

    private function redirectUrl(Payment $payment): string
    {
        return str_replace(
            '{reference}',
            rawurlencode((string) $payment->reference),
            $this->requiredConfig('redirect_url'),
        );
    }

    public function fetchPayment(PaymentAttempt $attempt): GatewayPaymentData
    {
        $attempt->loadMissing('payment');
        if (! is_string($attempt->provider_reference) || $attempt->provider_reference === '') {
            throw new ServiceUnavailableHttpException(null, __('payments.invalid_gateway_response'));
        }

        $response = $this->send(fn (PendingRequest $request): Response => $request
            ->withHeader('Authorization', $this->requiredConfig('secret_key'))
            ->get($this->baseUrl().'/v3/payment/sessions/'.rawurlencode($attempt->provider_reference).'/payment'));
        $data = $this->responseData($response);
        $status = $this->firstString($data, ['status', 'paymentStatus']);
        $amount = $data['amount'] ?? null;
        $currency = $this->firstString($data, ['currency']);

        if ($status === null || ! is_numeric($amount) || $currency === null) {
            throw new ServiceUnavailableHttpException(null, __('payments.invalid_gateway_response'));
        }

        return new GatewayPaymentData(
            status: $this->mapStatus($status),
            amountMinor: $this->amounts->toMinor((string) $amount, $currency),
            currency: strtoupper($currency),
            providerReference: $attempt->provider_reference,
            gatewayRequestId: $this->firstString($data, ['merchantOrderId', 'order']) ?? $attempt->gateway_request_id,
            providerData: array_filter([
                'transaction_id' => $this->firstString($data, ['transactionId']),
                'kashier_order_id' => $this->firstString($data, ['kashierOrderId']),
                'transaction_response_code' => $this->firstString($data, ['transactionResponseCode']),
            ], fn (mixed $value): bool => $value !== null),
        );
    }

    private function send(callable $callback): Response
    {
        try {
            $response = $callback(Http::acceptJson()
                ->asJson()
                ->connectTimeout($this->positiveIntegerConfig('connect_timeout_seconds'))
                ->timeout($this->positiveIntegerConfig('timeout_seconds')));
        } catch (ConnectionException $exception) {
            Log::warning('Kashier payment gateway connection failed.', ['exception' => $exception::class]);
            throw new ServiceUnavailableHttpException(null, __('payments.gateway_unavailable'), $exception);
        }

        if (! $response->successful()) {
            Log::warning('Kashier payment gateway request failed.', [
                'status' => $response->status(),
                'provider_code' => data_get($response->json(), 'error.code'),
            ]);
            throw new ServiceUnavailableHttpException(null, __('payments.gateway_unavailable'));
        }

        return $response;
    }

    /** @return array<string, mixed> */
    private function responseData(Response $response): array
    {
        $json = $response->json();
        if (! is_array($json)) {
            throw new ServiceUnavailableHttpException(null, __('payments.invalid_gateway_response'));
        }

        $data = $json['data'] ?? $json;
        if (is_array($data['payment'] ?? null)) {
            $data = $data['payment'];
        }

        if (! is_array($data)) {
            throw new ServiceUnavailableHttpException(null, __('payments.invalid_gateway_response'));
        }

        return $data;
    }

    private function mapStatus(string $status): PaymentAttemptStatusEnum
    {
        return match (strtoupper($status)) {
            'SUCCESS', 'PAID', 'CAPTURED' => PaymentAttemptStatusEnum::PAID,
            'PENDING', 'CREATED', 'OPENED', 'AUTHORIZED', 'AUTHENTICATION_IN_PROGRESS' => PaymentAttemptStatusEnum::PROCESSING,
            'EXPIRED' => PaymentAttemptStatusEnum::EXPIRED,
            'ABANDONED', 'CANCELLED' => PaymentAttemptStatusEnum::CANCELLED,
            'FAILURE', 'FAILED', 'REJECTED', 'VOIDED', 'REVERSED', 'REFUNDED' => PaymentAttemptStatusEnum::FAILED,
            default => throw ValidationException::withMessages([
                'payload' => [__('payments.invalid_webhook_payload')],
            ]),
        };
    }

    private function baseUrl(): string
    {
        $mode = (string) config('payments.gateways.kashier.mode');
        if (! in_array($mode, ['test', 'live'], true)) {
            throw new ServiceUnavailableHttpException(null, __('payments.gateway_configuration_incomplete'));
        }

        return rtrim((string) config("payments.gateways.kashier.{$mode}_base_url"), '/');
    }

    private function requiredConfig(string $key): string
    {
        $value = config("payments.gateways.kashier.{$key}");
        if (! is_string($value) || trim($value) === '') {
            throw new ServiceUnavailableHttpException(null, __('payments.gateway_configuration_incomplete'));
        }

        return trim($value);
    }

    private function positiveIntegerConfig(string $key): int
    {
        $value = config("payments.gateways.kashier.{$key}");
        if (! is_int($value) || $value < 1) {
            throw new ServiceUnavailableHttpException(null, __('payments.gateway_configuration_incomplete'));
        }

        return $value;
    }

    private function majorAmount(string $amount, string $currency): string
    {
        $currency = strtoupper($currency);
        $exponent = config("payments.currency_exponents.{$currency}");
        if (! is_int($exponent) || preg_match('/^\d+(?:\.\d+)?$/', $amount) !== 1) {
            throw new InvalidArgumentException(__('payments.invalid_amount'));
        }

        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $discarded = substr($fraction, $exponent);
        if ($discarded !== '' && trim($discarded, '0') !== '') {
            throw new InvalidArgumentException(__('payments.invalid_amount'));
        }

        if ($exponent === 0) {
            return $whole;
        }

        return $whole.'.'.substr(str_pad($fraction, $exponent, '0'), 0, $exponent);
    }

    /** @param array<string, mixed> $data @param list<string> $keys */
    private function firstString(array $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (is_string($data[$key] ?? null) && $data[$key] !== '') {
                return $data[$key];
            }
        }

        return null;
    }
}
