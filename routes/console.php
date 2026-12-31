<?php

use App\Modules\V1\HiringRequests\Application\Services\HiringInterviewWorkflow;
use App\Modules\V1\HiringRequests\Application\Services\HiringOfferExpirationService;
use App\Modules\V1\Notifications\Application\Services\NotificationReminderService;
use App\Modules\V1\Payments\Application\Services\ReconcilePendingPaymentsService;
use App\Modules\V1\TalentApplications\Application\Services\InterviewStateSynchronizer;
use App\Modules\V1\TalentApplications\Application\Services\TalentApplicationQuizService;
use App\Modules\V1\Trash\Application\Services\TrashService;
use App\Support\Security\ApiKeyAccessEventPruner;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(fn () => app(TalentApplicationQuizService::class)->expireDue())
    ->name('talent-quizzes:expire')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::call(fn () => app(InterviewStateSynchronizer::class)->synchronizeDue())
    ->name('talent-interviews:synchronize')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::call(fn () => app(HiringOfferExpirationService::class)->synchronizeDue())
    ->name('hiring-offers:expire')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::call(fn () => app(HiringInterviewWorkflow::class)->synchronizeDue())
    ->name('hiring-interviews:synchronize')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::call(fn () => app(NotificationReminderService::class)->sendDue())
    ->name('notifications:reminders')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::call(fn () => app(TrashService::class)->removeExpired())
    ->name('trash:remove-expired')
    ->dailyAt('02:00')
    ->withoutOverlapping();

Schedule::call(fn () => app(ReconcilePendingPaymentsService::class)->run())
    ->name('payments:reconcile')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::call(fn () => app(ApiKeyAccessEventPruner::class)->prune())
    ->name('api-key-access-events:prune')
    ->dailyAt('03:00')
    ->withoutOverlapping();

Schedule::command('currencies:sync-display-rates')
    ->dailyAt('04:00')
    ->withoutOverlapping();
