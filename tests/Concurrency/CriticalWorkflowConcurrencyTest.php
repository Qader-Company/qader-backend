<?php

namespace Tests\Concurrency;

use App\Modules\V1\Admins\Domain\Models\Admin;
use App\Modules\V1\Clients\Domain\Models\Client;
use App\Modules\V1\Countries\Domain\Models\Country;
use App\Modules\V1\Currencies\Domain\Models\Currency;
use App\Modules\V1\HiringRequests\Application\Services\HiringOfferWorkflow;
use App\Modules\V1\HiringRequests\Domain\Models\HiringOffer;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequest;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestEvent;
use App\Modules\V1\HiringRequests\Domain\Models\HiringRequestItem;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringOfferStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestItemStatusEnum;
use App\Modules\V1\HiringRequests\Domain\ValueObjects\HiringRequestStatusEnum;
use App\Modules\V1\JobForms\Application\Services\JobFormWorkflow;
use App\Modules\V1\JobForms\Domain\Models\JobPosting;
use App\Modules\V1\JobForms\Domain\ValueObjects\JobFormVersionStatusEnum;
use App\Modules\V1\JobForms\Domain\ValueObjects\JobPublishingStatusEnum;
use App\Modules\V1\JobTitles\Domain\Models\JobTitle;
use App\Modules\V1\Payments\Application\Data\PaymentWebhookData;
use App\Modules\V1\Payments\Application\Services\CreatePaymentCheckoutService;
use App\Modules\V1\Payments\Application\Services\ProcessPaymentWebhookService;
use App\Modules\V1\Payments\Domain\Models\Payment;
use App\Modules\V1\Payments\Domain\Models\PaymentAttempt;
use App\Modules\V1\Payments\Domain\Models\PaymentWebhookEvent;
use App\Modules\V1\Payments\Domain\ValueObjects\PaidServiceEnum;
use App\Modules\V1\Payments\Domain\ValueObjects\PaymentAttemptStatusEnum;
use App\Modules\V1\Payments\Domain\ValueObjects\PaymentStatusEnum;
use App\Modules\V1\Payments\Domain\ValueObjects\PaymentWebhookStatusEnum;
use App\Modules\V1\ProfessionalFields\Domain\Models\ProfessionalField;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use App\Modules\V1\Workspaces\Domain\Models\Workspace;
use App\Modules\V1\Workspaces\Domain\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Concerns\RunsConcurrentDatabaseActions;
use Tests\MySqlConcurrencyTestCase;
use Tests\Support\SeedsPaidServiceSettings;

class CriticalWorkflowConcurrencyTest extends MySqlConcurrencyTestCase
{
    use DatabaseMigrations;
    use RunsConcurrentDatabaseActions;
    use SeedsPaidServiceSettings;

    public function test_only_one_terminal_offer_decision_wins(): void
    {
        [$talentUser, $item] = $this->pendingOfferFixture();

        $results = $this->runConcurrently([
            fn (): string => app(HiringOfferWorkflow::class)->talentAccept(
                User::query()->findOrFail($talentUser->id),
                $item->id,
            )->status->value,
            fn (): string => app(HiringOfferWorkflow::class)->talentReject(
                User::query()->findOrFail($talentUser->id),
                $item->id,
            )->status->value,
        ]);

        $this->assertSame(1, collect($results)->where('ok', true)->count());
        $this->assertSame(1, collect($results)->where('exception', ConflictHttpException::class)->count());
        $this->assertContains(
            $item->fresh()->status,
            [HiringRequestItemStatusEnum::ACCEPTED, HiringRequestItemStatusEnum::REJECTED],
        );
        $this->assertContains(
            $item->latestOffer()->firstOrFail()->status,
            [HiringOfferStatusEnum::ACCEPTED, HiringOfferStatusEnum::REJECTED],
        );
        $this->assertSame(1, HiringRequestEvent::query()->whereIn('action', ['offer_accepted', 'offer_rejected'])->count());
    }

    public function test_parallel_checkout_requests_create_one_payment_and_one_attempt(): void
    {
        $this->seedPaidServiceSettings(['profile_expert_review_payment_required' => true]);
        [$user, $application] = $this->acceptedApplicationFixture();

        $results = $this->runConcurrently([
            fn (): array => $this->checkoutIds($user->id, $application->id),
            fn (): array => $this->checkoutIds($user->id, $application->id),
        ]);

        $this->assertTrue(collect($results)->every(fn (array $result): bool => $result['ok']));
        $this->assertSame($results[0]['result'], $results[1]['result']);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_attempts', 1);
    }

    public function test_paid_webhook_wins_when_paid_and_failed_events_run_together(): void
    {
        [$payment, $attempt, $paidEvent, $failedEvent] = $this->webhookFixture();

        $results = $this->runConcurrently([
            fn (): string => $this->processWebhook($paidEvent->id, 'paid-event', PaymentAttemptStatusEnum::PAID),
            fn (): string => $this->processWebhook($failedEvent->id, 'failed-event', PaymentAttemptStatusEnum::FAILED),
        ]);

        $this->assertTrue(collect($results)->every(fn (array $result): bool => $result['ok']));
        $this->assertSame(PaymentStatusEnum::PAID, $payment->fresh()->status);
        $this->assertSame(PaymentAttemptStatusEnum::PAID, $attempt->fresh()->attempt_status);
        $this->assertNotNull($payment->fresh()->paid_at);
        $this->assertSame(2, PaymentWebhookEvent::query()->where('processing_status', PaymentWebhookStatusEnum::PROCESSED)->count());
    }

    public function test_parallel_job_form_retries_return_one_submission(): void
    {
        $posting = $this->publishedJobPostingFixture();
        $idempotencyKey = (string) Str::uuid();

        $results = $this->runConcurrently([
            fn (): int => $this->submitJobApplication($posting->id, $idempotencyKey),
            fn (): int => $this->submitJobApplication($posting->id, $idempotencyKey),
        ]);

        $this->assertTrue(collect($results)->every(fn (array $result): bool => $result['ok']));
        $this->assertSame($results[0]['result'], $results[1]['result']);
        $this->assertDatabaseCount('job_form_submissions', 1);
    }

    /** @return array{User, HiringRequestItem} */
    private function pendingOfferFixture(): array
    {
        $country = Country::query()->create([
            'code' => 'EG',
            'is_active' => true,
            'en' => ['name' => 'Egypt'],
            'ar' => ['name' => 'مصر'],
        ]);
        $currency = Currency::query()->create([
            'code' => 'USD',
            'symbol' => '$',
            'is_active' => true,
            'en' => ['name' => 'US Dollar'],
            'ar' => ['name' => 'دولار أمريكي'],
        ]);
        $field = ProfessionalField::query()->create([
            'is_active' => true,
            'en' => ['name' => 'Software'],
            'ar' => ['name' => 'برمجيات'],
        ]);
        $jobTitle = JobTitle::query()->create(['name' => 'Backend Developer', 'is_active' => true]);
        $ownerUser = $this->user('mysql-owner@example.test', PortalTypeEnum::CLIENT);
        $client = Client::query()->create(['user_id' => $ownerUser->id]);
        $workspace = Workspace::query()->create([
            'owner_client_id' => $client->id,
            'name' => 'Concurrency Workspace',
            'description' => 'MySQL concurrency test workspace.',
            'is_company' => false,
            'country_id' => $country->id,
            'size_band' => '1-10',
        ]);
        $member = WorkspaceMember::query()->create([
            'workspace_id' => $workspace->id,
            'client_id' => $client->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);
        $talentUser = $this->user('mysql-talent@example.test', PortalTypeEnum::TALENT);
        $talent = Talent::query()->create([
            'user_id' => $talentUser->id,
            'professional_field_id' => $field->id,
            'job_title_id' => $jobTitle->id,
            'notice_period_days' => 30,
        ]);
        $request = HiringRequest::query()->create([
            'workspace_id' => $workspace->id,
            'created_by_member_id' => $member->id,
            'status' => HiringRequestStatusEnum::ACTIVE,
            'submitted_at' => now()->subHour(),
            'started_at' => now()->subMinutes(30),
        ]);
        $item = HiringRequestItem::query()->create([
            'hiring_request_id' => $request->id,
            'talent_id' => $talent->id,
            'job_title_id' => $jobTitle->id,
            'contract_type' => 'managed',
            'interview_required' => false,
            'status' => HiringRequestItemStatusEnum::OFFER,
        ]);
        HiringOffer::query()->create([
            'request_item_id' => $item->id,
            'proposed_by' => 'client',
            'salary_amount' => 6000,
            'currency_id' => $currency->id,
            'work_type' => 'full_time',
            'work_mode' => 'remote',
            'work_start_day' => 'sunday',
            'work_end_day' => 'thursday',
            'work_hours' => 8,
            'notice_period_days' => 30,
            'status' => HiringOfferStatusEnum::PENDING,
            'sent_at' => now(),
            'response_due_at' => now()->addDay(),
        ]);

        return [$talentUser, $item];
    }

    /** @return array{User, TalentApplication} */
    private function acceptedApplicationFixture(): array
    {
        $user = $this->user('mysql-payment-talent@example.test', PortalTypeEnum::TALENT);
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

    /** @return array{Payment, PaymentAttempt, PaymentWebhookEvent, PaymentWebhookEvent} */
    private function webhookFixture(): array
    {
        [$user, $application] = $this->acceptedApplicationFixture();
        $payment = Payment::query()->create([
            'reference' => (string) Str::uuid(),
            'purchase_key' => hash('sha256', 'mysql-concurrent-webhooks'),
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
            'provider_reference' => 'mysql-concurrent-reference',
            'attempt_status' => PaymentAttemptStatusEnum::PROCESSING,
        ]);
        $paidEvent = $this->webhookEvent($attempt, 'paid-event');
        $failedEvent = $this->webhookEvent($attempt, 'failed-event');

        return [$payment, $attempt, $paidEvent, $failedEvent];
    }

    private function publishedJobPostingFixture(): JobPosting
    {
        $adminUser = $this->user('mysql-job-admin@example.test', PortalTypeEnum::ADMIN);
        $admin = Admin::query()->create(['user_id' => $adminUser->id]);
        $field = ProfessionalField::query()->create([
            'is_active' => true,
            'en' => ['name' => 'Job Form Software'],
            'ar' => ['name' => 'برمجيات نموذج الوظيفة'],
        ]);
        $title = JobTitle::query()->create(['name' => 'MySQL Developer', 'is_active' => true]);
        $posting = JobPosting::query()->create([
            'professional_field_id' => $field->id,
            'job_title_id' => $title->id,
            'title' => 'MySQL Developer',
            'slug' => 'mysql-developer-'.Str::lower(Str::random(8)),
            'summary' => 'Concurrency-safe job application.',
            'about_role' => 'MySQL concurrency test role.',
            'work_type' => 'full_time',
            'work_mode' => 'remote',
            'status' => JobPublishingStatusEnum::PUBLISHED,
            'is_active' => true,
            'published_at' => now(),
            'created_by_admin_id' => $admin->id,
        ]);
        $posting->versions()->create([
            'version_number' => 1,
            'status' => JobFormVersionStatusEnum::PUBLISHED,
            'job_details_snapshot' => ['title' => 'MySQL Developer'],
            'identity_fields_snapshot' => ['applicant_name', 'email', 'phone_country_code', 'phone_number', 'cv'],
            'published_at' => now(),
        ]);

        return $posting;
    }

    /** @return array{payment_id: int, attempt_id: int} */
    private function checkoutIds(int $userId, int $applicationId): array
    {
        $checkout = app(CreatePaymentCheckoutService::class)->forTalent(
            User::query()->findOrFail($userId),
            TalentApplication::query()->findOrFail($applicationId),
        );

        return [
            'payment_id' => $checkout['payment']->id,
            'attempt_id' => $checkout['attempt']?->id,
        ];
    }

    private function processWebhook(int $eventId, string $providerEventId, PaymentAttemptStatusEnum $status): string
    {
        $event = PaymentWebhookEvent::query()->findOrFail($eventId);
        app(ProcessPaymentWebhookService::class)->process($event, new PaymentWebhookData(
            eventId: $providerEventId,
            eventType: 'payment.updated',
            status: $status,
            amountMinor: 1000,
            currency: 'USD',
            payload: ['event_id' => $providerEventId],
        ));

        return $event->fresh()->processing_status->value;
    }

    private function submitJobApplication(int $postingId, string $idempotencyKey): int
    {
        $path = tempnam(sys_get_temp_dir(), 'qader-cv-');
        if ($path === false) {
            throw new \RuntimeException('Unable to create a temporary CV file.');
        }
        file_put_contents($path, "%PDF-1.4\nconcurrency-resume-content");

        try {
            $submission = app(JobFormWorkflow::class)->submit(
                JobPosting::query()->findOrFail($postingId),
                [
                    'applicant_name' => 'Concurrent Applicant',
                    'email' => 'concurrent-applicant@example.test',
                    'phone_country_code' => '+20',
                    'phone_number' => '1001234567',
                    'cv' => new UploadedFile($path, 'resume.pdf', 'application/pdf', null, true),
                    'consent' => true,
                    'idempotency_key' => $idempotencyKey,
                    'answers' => [],
                ],
            );

            return $submission->id;
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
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

    private function user(string $email, PortalTypeEnum $portal): User
    {
        return User::query()->create([
            'first_name' => 'MySQL',
            'last_name' => 'Concurrency',
            'email' => $email,
            'password' => 'Password123!',
            'type' => $portal,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
    }
}
