<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiKey;
use App\Modules\V1\Clients\Domain\Models\Client;
use App\Modules\V1\Countries\Domain\Models\Country;
use App\Modules\V1\Payments\Application\Data\PaymentWebhookData;
use App\Modules\V1\Payments\Application\Jobs\ProcessPaymentWebhookJob;
use App\Modules\V1\Payments\Application\Services\CreatePaymentCheckoutService;
use App\Modules\V1\Payments\Application\Services\PaidServiceAccessService;
use App\Modules\V1\Payments\Application\Services\ProcessPaymentWebhookService;
use App\Modules\V1\Payments\Domain\Models\Payment;
use App\Modules\V1\Payments\Domain\Models\PaymentAttempt;
use App\Modules\V1\Payments\Domain\Models\PaymentWebhookEvent;
use App\Modules\V1\Payments\Domain\ValueObjects\PaidServiceEnum;
use App\Modules\V1\Payments\Domain\ValueObjects\PaymentAttemptStatusEnum;
use App\Modules\V1\Payments\Domain\ValueObjects\PaymentStatusEnum;
use App\Modules\V1\Payments\Domain\ValueObjects\PaymentWebhookStatusEnum;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SeedsPaidServiceSettings;
use Tests\TestCase;

class PaymentFoundationTest extends TestCase
{
    use RefreshDatabase;
    use SeedsPaidServiceSettings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedPaidServiceSettings([
            'profile_expert_review_payment_required' => true,
            'detailed_rejection_feedback_payment_required' => true,
            'qader_expert_opinion_payment_required' => true,
        ]);
    }

    public function test_reading_a_non_final_payment_reconciles_it_with_the_gateway(): void
    {
        $this->withoutMiddleware(CheckApiKey::class);
        [$payment, $attempt] = $this->processingPaymentAttempt();
        $payment->update(['status' => PaymentStatusEnum::PENDING]);
        $attempt->update(['attempt_status' => PaymentAttemptStatusEnum::PENDING]);
        Sanctum::actingAs($payment->payer, ['access', 'talent']);

        $this->getJson("/api/v1/talent/payments/{$payment->reference}")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing');

        $this->assertDatabaseHas('payment_webhook_events', [
            'payment_attempt_id' => $attempt->id,
            'event_type' => 'payment.reconciled',
            'processing_status' => PaymentWebhookStatusEnum::PROCESSED->value,
        ]);
    }

    public function test_backend_reuses_the_same_payment_and_active_attempt_for_the_same_purchase(): void
    {
        [$user, $application] = $this->acceptedTalentApplication();
        $service = app(CreatePaymentCheckoutService::class);

        $first = $service->forTalent($user, $application);
        $second = $service->forTalent($user, $application);

        $this->assertSame($first['payment']->id, $second['payment']->id);
        $this->assertSame($first['attempt']->id, $second['attempt']->id);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_attempts', 1);
    }

    public function test_backend_creates_a_new_attempt_after_the_previous_attempt_fails(): void
    {
        [$user, $application] = $this->acceptedTalentApplication();
        $service = app(CreatePaymentCheckoutService::class);
        $first = $service->forTalent($user, $application);

        $first['attempt']->update([
            'attempt_status' => PaymentAttemptStatusEnum::FAILED,
            'completed_at' => now(),
        ]);
        $first['payment']->update(['status' => PaymentStatusEnum::FAILED]);

        $second = $service->forTalent($user, $application);

        $this->assertSame($first['payment']->id, $second['payment']->id);
        $this->assertNotSame($first['attempt']->id, $second['attempt']->id);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_attempts', 2);
    }

    public function test_paid_payment_is_reused_without_creating_another_attempt(): void
    {
        [$user, $application] = $this->acceptedTalentApplication();
        $service = app(CreatePaymentCheckoutService::class);
        $first = $service->forTalent($user, $application);

        $first['attempt']->update([
            'attempt_status' => PaymentAttemptStatusEnum::PAID,
            'completed_at' => now(),
        ]);
        $first['payment']->update([
            'status' => PaymentStatusEnum::PAID,
            'paid_at' => now(),
        ]);

        $second = $service->forTalent($user, $application);

        $this->assertSame($first['payment']->id, $second['payment']->id);
        $this->assertNull($second['attempt']);
        $this->assertNull($second['session']);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_attempts', 1);
    }

    public function test_signed_webhook_marks_payment_paid_and_duplicate_is_ignored(): void
    {
        [$user, $application] = $this->acceptedTalentApplication();
        $payment = Payment::query()->create([
            'reference' => (string) Str::uuid(),
            'purchase_key' => hash('sha256', 'webhook-test'),
            'payer_user_id' => $user->id,
            'talent_id' => $application->talent_id,
            'talent_application_id' => $application->id,
            'service' => PaidServiceEnum::PROFILE_EXPERT_REVIEW,
            'amount' => '10.0000',
            'currency' => 'USD',
            'status' => PaymentStatusEnum::PROCESSING,
        ]);
        $attempt = PaymentAttempt::query()->create([
            'payment_id' => $payment->id,
            'gateway_request_id' => (string) Str::uuid(),
            'provider' => 'fake',
            'provider_reference' => 'fake-reference-1',
            'attempt_status' => PaymentAttemptStatusEnum::PROCESSING,
        ]);
        $payload = json_encode([
            'event_id' => 'evt-1',
            'event_type' => 'payment.paid',
            'gateway_request_id' => $attempt->gateway_request_id,
            'provider_reference' => $attempt->provider_reference,
            'status' => 'paid',
            'amount_minor' => 1000,
            'currency' => 'USD',
        ], JSON_THROW_ON_ERROR);
        $request = Request::create('/webhook', 'POST', [], [], [], [
            'HTTP_X_PAYMENT_SIGNATURE' => hash_hmac('sha256', $payload, 'test-payment-secret'),
            'CONTENT_TYPE' => 'application/json',
        ], $payload);
        $processor = app(ProcessPaymentWebhookService::class);

        $processor->handle('fake', $request);
        $processor->handle('fake', $request);

        $this->assertSame(PaymentStatusEnum::PAID, $payment->fresh()->status);
        $this->assertNotNull($payment->fresh()->paid_at);
        $this->assertDatabaseCount('payment_webhook_events', 1);
        $this->assertSame('processed', PaymentWebhookEvent::query()->firstOrFail()->processing_status->value);
    }

    public function test_webhook_without_provider_reference_finds_the_attempt_by_gateway_request_id(): void
    {
        [, $firstAttempt] = $this->processingPaymentAttempt();
        [, $targetAttempt] = $this->processingPaymentAttempt();
        $payload = json_encode([
            'event_id' => 'evt-gateway-request-fallback',
            'event_type' => 'payment.processing',
            'gateway_request_id' => $targetAttempt->gateway_request_id,
            'provider_reference' => null,
            'status' => 'processing',
            'amount_minor' => 1000,
            'currency' => 'USD',
        ], JSON_THROW_ON_ERROR);
        $request = Request::create('/webhook', 'POST', [], [], [], [
            'HTTP_X_PAYMENT_SIGNATURE' => hash_hmac('sha256', $payload, 'test-payment-secret'),
            'CONTENT_TYPE' => 'application/json',
        ], $payload);
        Queue::fake();

        $event = app(ProcessPaymentWebhookService::class)->handle('fake', $request);

        $this->assertNotSame($firstAttempt->id, $event->payment_attempt_id);
        $this->assertSame($targetAttempt->id, $event->payment_attempt_id);
    }

    public function test_late_failed_webhook_cannot_reverse_a_paid_payment(): void
    {
        [$payment, $attempt] = $this->processingPaymentAttempt();
        $processor = app(ProcessPaymentWebhookService::class);

        $paidEvent = $this->webhookEvent($attempt, 'evt-paid');
        $processor->process($paidEvent, $this->webhookData('evt-paid', PaymentAttemptStatusEnum::PAID));

        $failedEvent = $this->webhookEvent($attempt, 'evt-failed');
        $processor->process($failedEvent, $this->webhookData('evt-failed', PaymentAttemptStatusEnum::FAILED));

        $this->assertSame(PaymentStatusEnum::PAID, $payment->fresh()->status);
        $this->assertSame(PaymentAttemptStatusEnum::PAID, $attempt->fresh()->attempt_status);
        $this->assertNotNull($payment->fresh()->paid_at);
        $this->assertSame(PaymentWebhookStatusEnum::PROCESSED, $failedEvent->fresh()->processing_status);
    }

    public function test_late_paid_webhook_can_recover_a_previously_failed_attempt(): void
    {
        [$payment, $attempt] = $this->processingPaymentAttempt();
        $processor = app(ProcessPaymentWebhookService::class);

        $failedEvent = $this->webhookEvent($attempt, 'evt-failed-first');
        $processor->process($failedEvent, $this->webhookData('evt-failed-first', PaymentAttemptStatusEnum::FAILED));

        $paidEvent = $this->webhookEvent($attempt, 'evt-paid-late');
        $processor->process($paidEvent, $this->webhookData('evt-paid-late', PaymentAttemptStatusEnum::PAID));

        $this->assertSame(PaymentStatusEnum::PAID, $payment->fresh()->status);
        $this->assertSame(PaymentAttemptStatusEnum::PAID, $attempt->fresh()->attempt_status);
        $this->assertNotNull($payment->fresh()->paid_at);
    }

    public function test_database_queue_retries_a_failed_webhook_then_processes_it_once(): void
    {
        [$payment, $attempt] = $this->processingPaymentAttempt();
        $event = $this->webhookEvent($attempt, 'evt-queued-retry');
        $data = $this->webhookData('evt-queued-retry', PaymentAttemptStatusEnum::PAID, 999);
        $this->useDatabaseQueue();

        Queue::connection('database')->push(new ProcessPaymentWebhookJob($event->id, $data));
        $this->runOneDatabaseQueueJob();

        $this->assertSame(PaymentWebhookStatusEnum::FAILED, $event->fresh()->processing_status);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('failed_jobs', 0);

        $payment->update(['amount' => '9.9900']);
        DB::table('jobs')->update(['available_at' => 0]);
        $this->runOneDatabaseQueueJob();

        $this->assertSame(PaymentStatusEnum::PAID, $payment->fresh()->status);
        $this->assertSame(PaymentAttemptStatusEnum::PAID, $attempt->fresh()->attempt_status);
        $this->assertSame(PaymentWebhookStatusEnum::PROCESSED, $event->fresh()->processing_status);
        $this->assertDatabaseCount('payment_webhook_events', 1);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_database_queue_moves_webhook_to_failed_jobs_after_exhausting_attempts(): void
    {
        [, $attempt] = $this->processingPaymentAttempt();
        $event = $this->webhookEvent($attempt, 'evt-queued-exhausted');
        $data = $this->webhookData('evt-queued-exhausted', PaymentAttemptStatusEnum::PAID, 999);
        $this->useDatabaseQueue();

        Queue::connection('database')->push(new ProcessPaymentWebhookJob($event->id, $data));
        foreach (range(1, 3) as $attemptNumber) {
            DB::table('jobs')->update(['available_at' => 0]);
            $this->runOneDatabaseQueueJob();

            $this->assertSame(PaymentWebhookStatusEnum::FAILED, $event->fresh()->processing_status);
            $this->assertDatabaseCount('jobs', $attemptNumber < 3 ? 1 : 0);
        }

        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertSame(PaymentAttemptStatusEnum::PROCESSING, $attempt->fresh()->attempt_status);
        $this->assertSame(__('payments.webhook_amount_mismatch'), $event->fresh()->processing_error);
    }

    public function test_client_purchase_is_shared_by_all_workspaces_of_the_same_owner(): void
    {
        [$talentUser] = $this->acceptedTalentApplication();
        $talent = $talentUser->talent()->firstOrFail();
        $ownerUser = User::query()->create([
            'first_name' => 'Owner',
            'last_name' => 'Client',
            'email' => Str::uuid().'@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::CLIENT,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $owner = Client::query()->create(['user_id' => $ownerUser->id]);
        $country = Country::query()->create([
            'code' => 'EG',
            'is_active' => true,
            'en' => ['name' => 'Egypt'],
            'ar' => ['name' => 'مصر'],
        ]);
        $firstWorkspace = Workspace::query()->create([
            'owner_client_id' => $owner->id,
            'name' => 'First',
            'description' => 'First workspace',
            'is_company' => false,
            'country_id' => $country->id,
            'size_band' => '1-10',
        ]);
        $secondWorkspace = Workspace::query()->create([
            'owner_client_id' => $owner->id,
            'name' => 'Second',
            'description' => 'Second workspace',
            'is_company' => false,
            'country_id' => $country->id,
            'size_band' => '1-10',
        ]);

        Payment::query()->create([
            'reference' => (string) Str::uuid(),
            'purchase_key' => hash('sha256', 'shared-owner-purchase'),
            'payer_user_id' => $ownerUser->id,
            'owner_client_id' => $owner->id,
            'talent_id' => $talent->id,
            'service' => PaidServiceEnum::QADER_EXPERT_OPINION,
            'amount' => '250.0000',
            'currency' => 'EGP',
            'status' => PaymentStatusEnum::PAID,
            'paid_at' => now(),
        ]);

        $access = app(PaidServiceAccessService::class);

        $this->assertTrue($access->clientHasExpertOpinion($firstWorkspace, $talent));
        $this->assertTrue($access->clientHasExpertOpinion($secondWorkspace, $talent));
    }

    /** @return array{User, TalentApplication} */
    private function acceptedTalentApplication(): array
    {
        $user = User::query()->create([
            'first_name' => 'Paid',
            'last_name' => 'Talent',
            'email' => Str::uuid().'@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $talent = Talent::query()->create(['user_id' => $user->id]);
        $application = TalentApplication::query()->create([
            'talent_id' => $talent->id,
            'status' => TalentApplicationStatusEnum::ACCEPTED,
            'submitted_at' => now(),
            'submission_snapshot' => [],
            'profile_completion_at_submission' => 100,
            'snapshot_version' => 1,
            'snapshot_captured_at' => now(),
        ]);

        return [$user, $application];
    }

    /** @return array{Payment, PaymentAttempt} */
    private function processingPaymentAttempt(): array
    {
        [$user, $application] = $this->acceptedTalentApplication();
        $payment = Payment::query()->create([
            'reference' => (string) Str::uuid(),
            'purchase_key' => hash('sha256', (string) Str::uuid()),
            'payer_user_id' => $user->id,
            'talent_id' => $application->talent_id,
            'talent_application_id' => $application->id,
            'service' => PaidServiceEnum::PROFILE_EXPERT_REVIEW,
            'amount' => '10.0000',
            'currency' => 'USD',
            'status' => PaymentStatusEnum::PROCESSING,
        ]);
        $attempt = PaymentAttempt::query()->create([
            'payment_id' => $payment->id,
            'gateway_request_id' => (string) Str::uuid(),
            'provider' => 'fake',
            'provider_reference' => 'reference-'.Str::lower(Str::random(10)),
            'attempt_status' => PaymentAttemptStatusEnum::PROCESSING,
        ]);

        return [$payment, $attempt];
    }

    private function webhookEvent(PaymentAttempt $attempt, string $eventId): PaymentWebhookEvent
    {
        return PaymentWebhookEvent::query()->create([
            'payment_attempt_id' => $attempt->id,
            'event_id' => $eventId,
            'event_type' => 'payment.updated',
            'payload' => ['event_id' => $eventId],
            'processing_status' => PaymentWebhookStatusEnum::RECEIVED,
        ]);
    }

    private function webhookData(
        string $eventId,
        PaymentAttemptStatusEnum $status,
        int $amountMinor = 1000,
    ): PaymentWebhookData {
        return new PaymentWebhookData(
            eventId: $eventId,
            eventType: 'payment.updated',
            status: $status,
            amountMinor: $amountMinor,
            currency: 'USD',
            payload: ['event_id' => $eventId],
        );
    }

    private function useDatabaseQueue(): void
    {
        config()->set('queue.default', 'database');
        config()->set('queue.connections.database.connection');
    }

    private function runOneDatabaseQueueJob(): void
    {
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--sleep' => 0,
            '--tries' => 3,
        ]);
    }
}
