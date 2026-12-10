<?php

namespace Tests\Unit;

use App\Modules\V1\Payments\Application\Services\MinorAmountConverter;
use App\Modules\V1\Payments\Domain\Models\Payment;
use App\Modules\V1\Payments\Domain\Models\PaymentAttempt;
use App\Modules\V1\Payments\Domain\ValueObjects\PaidServiceEnum;
use App\Modules\V1\Payments\Domain\ValueObjects\PaymentAttemptStatusEnum;
use App\Modules\V1\Payments\Domain\ValueObjects\PaymentStatusEnum;
use App\Modules\V1\Payments\Infrastructure\Gateways\KashierPaymentGateway;
use App\Modules\V1\Payments\Infrastructure\Gateways\KashierWebhookSignatureVerifier;
use App\Modules\V1\Users\Domain\Models\User;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

class KashierPaymentGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('payments.gateways.kashier', array_merge(
            config('payments.gateways.kashier'),
            [
                'mode' => 'test',
                'merchant_id' => 'MID-TEST',
                'payment_api_key' => 'test-payment-api-key',
                'secret_key' => 'ksk_test_secret',
                'redirect_url' => 'https://frontend.example.test/payment/result?reference={reference}',
                'allowed_methods' => 'card,wallet',
                'session_ttl_minutes' => 30,
                'max_failure_attempts' => 3,
                'connect_timeout_seconds' => 5,
                'timeout_seconds' => 15,
            ],
        ));
        Http::preventStrayRequests();
    }

    public function test_it_creates_a_redirect_checkout_session_without_exposing_secrets(): void
    {
        Http::fake([
            'https://test-api.kashier.io/v3/payment/sessions' => Http::response([
                'status' => 'CREATED',
                '_id' => 'session_123',
                'sessionUrl' => 'https://payments.kashier.io/session/session_123',
            ]),
        ]);

        $attempt = $this->attempt();
        $session = $this->gateway()->createCheckout($attempt);

        $this->assertSame('redirect', $session->mode->value);
        $this->assertSame('session_123', $session->providerReference);
        $this->assertSame('https://payments.kashier.io/session/session_123', $session->checkoutUrl);
        $this->assertSame(['provider' => 'kashier'], $session->publicConfig);

        Http::assertSent(function (ClientRequest $request) use ($attempt): bool {
            $body = $request->data();

            return $request->hasHeader('Authorization', 'ksk_test_secret')
                && $request->hasHeader('api-key', 'test-payment-api-key')
                && $body['order'] === $attempt->gateway_request_id
                && $body['amount'] === '100.00'
                && $body['currency'] === 'EGP'
                && $body['merchantId'] === 'MID-TEST'
                && $body['merchantRedirect'] === 'https://frontend.example.test/payment/result?reference='.$attempt->payment->reference
                && $body['allowedMethods'] === 'card,wallet'
                && $body['enable3DS'] === true
                && ! array_key_exists('serverWebhook', $body);
        });
    }

    public function test_it_verifies_and_normalizes_a_successful_webhook(): void
    {
        $attempt = $this->attempt();
        $payload = [
            'event' => 'pay',
            'data' => [
                'status' => 'SUCCESS',
                'amount' => '100.00',
                'currency' => 'EGP',
                'merchantOrderId' => $attempt->gateway_request_id,
                'transactionId' => 'txn_123',
                'kashierOrderId' => 'order_123',
                'method' => 'card',
                'transactionResponseCode' => '00',
                'signatureKeys' => [
                    'transactionId',
                    'currency',
                    'merchantOrderId',
                    'amount',
                    'status',
                ],
            ],
        ];
        $request = $this->webhookRequest($payload);

        $data = $this->gateway()->parseWebhook($request);

        $this->assertSame('txn_123:success', $data->eventId);
        $this->assertSame(PaymentAttemptStatusEnum::PAID, $data->status);
        $this->assertSame(10000, $data->amountMinor);
        $this->assertSame('EGP', $data->currency);
        $this->assertSame($attempt->gateway_request_id, $data->gatewayRequestId);
        $this->assertNull($data->providerReference);
        $this->assertSame('txn_123', $data->providerData['transactionId']);
    }

    public function test_it_rejects_a_webhook_with_an_invalid_signature(): void
    {
        $request = Request::create('/webhook', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_KASHIER_SIGNATURE' => str_repeat('0', 64),
        ], json_encode([
            'data' => [
                'status' => 'SUCCESS',
                'signatureKeys' => ['status'],
            ],
        ], JSON_THROW_ON_ERROR));

        $this->expectException(AccessDeniedHttpException::class);

        $this->gateway()->parseWebhook($request);
    }

    public function test_it_rejects_a_webhook_when_a_required_business_field_is_not_signed(): void
    {
        $attempt = $this->attempt();
        $payload = [
            'event' => 'pay',
            'data' => [
                'status' => 'SUCCESS',
                'amount' => '100.00',
                'currency' => 'EGP',
                'merchantOrderId' => $attempt->gateway_request_id,
                'transactionId' => 'txn_123',
                'signatureKeys' => ['currency', 'merchantOrderId', 'status', 'transactionId'],
            ],
        ];

        $this->expectException(AccessDeniedHttpException::class);

        $this->gateway()->parseWebhook($this->webhookRequest($payload));
    }

    public function test_it_fetches_and_normalizes_a_session_payment(): void
    {
        Http::fake([
            'https://test-api.kashier.io/v3/payment/sessions/session_123/payment' => Http::response([
                'message' => 'success',
                'data' => [
                    'sessionId' => 'session_123',
                    'status' => 'PENDING',
                    'amount' => '100.00',
                    'currency' => 'EGP',
                    'merchantOrderId' => '0f739f83-40fc-49dd-9970-bdaf99bf458e',
                    'transactionId' => 'txn_456',
                ],
            ]),
        ]);
        $attempt = $this->attempt('session_123');

        $data = $this->gateway()->fetchPayment($attempt);

        $this->assertSame(PaymentAttemptStatusEnum::PROCESSING, $data->status);
        $this->assertSame(10000, $data->amountMinor);
        $this->assertSame('EGP', $data->currency);
        $this->assertSame('session_123', $data->providerReference);
        $this->assertSame('txn_456', $data->providerData['transaction_id']);
        Http::assertSent(fn (ClientRequest $request): bool => $request->hasHeader('Authorization', 'ksk_test_secret'));
    }

    private function gateway(): KashierPaymentGateway
    {
        return new KashierPaymentGateway(
            app(MinorAmountConverter::class),
            app(KashierWebhookSignatureVerifier::class),
        );
    }

    private function attempt(?string $providerReference = null): PaymentAttempt
    {
        $user = new User([
            'email' => 'payer@example.test',
        ]);
        $user->id = 41;

        $payment = new Payment([
            'reference' => (string) Str::uuid(),
            'payer_user_id' => $user->id,
            'service' => PaidServiceEnum::DETAILED_REJECTION_FEEDBACK,
            'amount' => '100.0000',
            'currency' => 'EGP',
            'status' => PaymentStatusEnum::PROCESSING,
        ]);
        $payment->setRelation('payer', $user);

        $attempt = new PaymentAttempt([
            'gateway_request_id' => (string) Str::uuid(),
            'provider' => 'kashier',
            'provider_reference' => $providerReference,
            'attempt_status' => PaymentAttemptStatusEnum::PROCESSING,
        ]);
        $attempt->setRelation('payment', $payment);

        return $attempt;
    }

    /** @param array<string, mixed> $payload */
    private function webhookRequest(array $payload): Request
    {
        $data = $payload['data'];
        $keys = $data['signatureKeys'];
        sort($keys, SORT_STRING);
        $signed = [];
        foreach ($keys as $key) {
            $signed[$key] = $data[$key];
        }
        $signature = hash_hmac(
            'sha256',
            http_build_query($signed, '', '&', PHP_QUERY_RFC3986),
            'test-payment-api-key',
        );

        return Request::create('/webhook', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_KASHIER_SIGNATURE' => $signature,
        ], json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
