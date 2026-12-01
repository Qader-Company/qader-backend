<?php

namespace Tests\Unit;

use App\Modules\V1\Notifications\Application\Jobs\DispatchDomainNotification;
use App\Modules\V1\Notifications\Application\Notifications\PlatformNotification;
use App\Modules\V1\Payments\Application\Data\PaymentWebhookData;
use App\Modules\V1\Payments\Application\Jobs\ProcessPaymentWebhookJob;
use App\Modules\V1\Payments\Domain\ValueObjects\PaymentAttemptStatusEnum;
use Tests\TestCase;

class QueueResiliencePolicyTest extends TestCase
{
    public function test_critical_async_jobs_have_bounded_retries_and_backoff(): void
    {
        $webhook = new ProcessPaymentWebhookJob(1, new PaymentWebhookData(
            eventId: 'evt-test',
            eventType: 'payment.updated',
            status: PaymentAttemptStatusEnum::PAID,
            amountMinor: 1000,
            currency: 'USD',
            payload: [],
        ));
        $domainNotification = new DispatchDomainNotification('test.event', []);
        $platformNotification = new PlatformNotification([
            'type' => 'test_event',
            'title' => 'notifications.test.title',
            'body' => 'notifications.test.body',
            'params' => [],
            'target_id' => 1,
        ]);

        foreach ([$webhook, $domainNotification, $platformNotification] as $retryable) {
            $this->assertSame(3, $retryable->tries);
            $this->assertSame([10, 30, 90], $retryable->backoff);
        }
    }
}
