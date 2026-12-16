<?php

namespace Tests\Feature;

use App\Modules\V1\AccessControl\Domain\Models\Role;
use App\Modules\V1\Admins\Domain\Models\Admin;
use App\Modules\V1\TalentApplications\Application\Contracts\InterviewCalendarGatewayInterface;
use App\Modules\V1\TalentApplications\Application\Data\CalendarMeetingData;
use App\Modules\V1\TalentApplications\Application\Services\AdminInterviewQueryService;
use App\Modules\V1\TalentApplications\Application\Services\InterviewStateSynchronizer;
use App\Modules\V1\TalentApplications\Application\Services\TalentApplicationReviewWorkflow;
use App\Modules\V1\TalentApplications\Application\Services\TalentInterviewWorkflow;
use App\Modules\V1\TalentApplications\Domain\Models\Interview;
use App\Modules\V1\TalentApplications\Domain\Models\InterviewSlot;
use App\Modules\V1\TalentApplications\Domain\Models\TalentApplication;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\InterviewSlotStatusEnum;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\InterviewStatusEnum;
use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationStatusEnum;
use App\Modules\V1\TalentApplications\Presentation\Http\Resources\TalentInterviewResource;
use App\Modules\V1\Talents\Domain\Models\Talent;
use App\Modules\V1\Users\Domain\Models\User;
use App\Modules\V1\Users\Domain\ValueObjects\PortalTypeEnum;
use Database\Seeders\AdminRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Tests\TestCase;

class TalentInterviewWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private FakeInterviewCalendarGateway $calendar;

    private TalentApplicationReviewWorkflow $adminWorkflow;

    private TalentInterviewWorkflow $talentWorkflow;

    private Admin $reviewer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, AdminRoleSeeder::class]);
        $this->calendar = new FakeInterviewCalendarGateway;
        $this->app->instance(InterviewCalendarGatewayInterface::class, $this->calendar);
        $this->adminWorkflow = app(TalentApplicationReviewWorkflow::class);
        $this->talentWorkflow = app(TalentInterviewWorkflow::class);
        $this->reviewer = $this->createReviewer();
    }

    public function test_talent_selects_an_online_slot_and_google_meet_is_saved(): void
    {
        [$talent, $interview] = $this->createScheduledInterview();
        $selected = $interview->slots->first();

        $result = $this->talentWorkflow->selectSlot($talent, $selected->id);

        $this->assertSame(InterviewStatusEnum::CONFIRMED, $result->status);
        $this->assertSame('calendar-event-1', $result->google_calendar_event_id);
        $this->assertSame('https://meet.google.com/demo-room', $result->meeting_url);
        $this->assertDatabaseHas('interview_slots', [
            'id' => $selected->id,
            'status' => InterviewSlotStatusEnum::SELECTED->value,
        ]);
        $this->assertSame(1, InterviewSlot::query()
            ->where('interview_id', $interview->id)
            ->where('status', InterviewSlotStatusEnum::EXPIRED->value)
            ->count());
        $this->assertCount(1, $this->calendar->createdSlots);
        $this->assertDatabaseHas('talent_applications', [
            'id' => $interview->application_id,
            'status' => TalentApplicationStatusEnum::SCHEDULED->value,
        ]);
    }

    public function test_admin_interview_actions_are_empty_when_application_is_missing(): void
    {
        $interview = new Interview;
        $interview->setRelation('application', null);

        $actions = app(AdminInterviewQueryService::class)->availableActions(
            $interview,
            $this->reviewer->user()->firstOrFail(),
            $this->reviewer,
        );

        $this->assertSame([], $actions);
    }

    public function test_talent_selects_an_online_slot_using_manual_meeting_url_without_google_calendar(): void
    {
        [$talent, $interview] = $this->createScheduledInterview('https://meet.google.com/manual-room');
        $selected = $interview->slots->first();

        $result = $this->talentWorkflow->selectSlot($talent, $selected->id);

        $this->assertSame(InterviewStatusEnum::CONFIRMED, $result->status);
        $this->assertNull($result->google_calendar_event_id);
        $this->assertSame('https://meet.google.com/manual-room', $result->meeting_url);
        $this->assertSame([], $this->calendar->createdSlots);
    }

    public function test_calendar_outage_returns_a_validation_error_without_consuming_the_slot(): void
    {
        [$talent, $interview] = $this->createScheduledInterview();
        $selected = $interview->slots->first();
        $this->calendar->unavailable = true;

        try {
            $this->talentWorkflow->selectSlot($talent, $selected->id);
            $this->fail('A calendar outage must not confirm an online interview without a meeting URL.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                [__('talents.interview.meeting_link_unavailable')],
                $exception->errors()['slot'],
            );
        }

        $this->assertDatabaseHas('interview_slots', [
            'id' => $selected->id,
            'status' => InterviewSlotStatusEnum::AVAILABLE->value,
        ]);
        $this->assertDatabaseHas('interviews', [
            'id' => $interview->id,
            'status' => InterviewStatusEnum::AWAITING_SLOT_SELECTION->value,
        ]);
    }

    public function test_reviewer_can_replace_slots_after_every_available_slot_has_expired(): void
    {
        [, $interview] = $this->createScheduledInterview();
        $interview->slots()->get()->each(function (InterviewSlot $slot, int $index): void {
            $slot->update([
                'starts_at' => now()->subHours(4 - $index),
                'ends_at' => now()->subHours(3 - $index),
            ]);
        });
        $interview->unsetRelation('slots');

        $this->assertTrue($interview->hasOnlyExpiredSlots());
        $this->assertTrue($interview->needsReplacementSlots());

        $replacement = $this->adminWorkflow->replaceInterviewSlots($interview->application_id, [
            'slots' => [
                [
                    'mode' => 'online',
                    'start' => now()->addDays(3)->startOfHour()->toISOString(),
                ],
                [
                    'mode' => 'online',
                    'start' => now()->addDays(3)->startOfHour()->addHours(2)->toISOString(),
                ],
            ],
        ], $this->reviewer);

        $this->assertSame(InterviewStatusEnum::AWAITING_SLOT_SELECTION, $replacement->status);
        $this->assertSame(2, $replacement->slots()
            ->where('status', InterviewSlotStatusEnum::CANCELLED->value)
            ->count());
        $this->assertSame(2, $replacement->slots()
            ->where('status', InterviewSlotStatusEnum::AVAILABLE->value)
            ->count());
    }

    public function test_talent_can_reject_all_available_slots_with_a_reason(): void
    {
        [$talent, $interview] = $this->createScheduledInterview();

        $result = $this->talentWorkflow->rejectAllSlots(
            $talent,
            'I am unavailable on all offered dates.',
        );

        $this->assertSame(InterviewStatusEnum::AWAITING_NEW_SLOTS, $result->status);
        $this->assertSame('I am unavailable on all offered dates.', $result->rejected_slots_reason);
        $this->assertSame(1, $result->slot_rejection_count);
        $this->assertSame(2, InterviewSlot::query()
            ->where('interview_id', $interview->id)
            ->where('status', InterviewSlotStatusEnum::REJECTED_BY_TALENT->value)
            ->count());

        $payload = json_decode(
            json_encode((new TalentInterviewResource($result))->resolve(), JSON_THROW_ON_ERROR),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertCount(2, $payload['slot_history']);
        $this->assertSame(
            [
                InterviewSlotStatusEnum::REJECTED_BY_TALENT->value,
                InterviewSlotStatusEnum::REJECTED_BY_TALENT->value,
            ],
            collect($payload['slot_history'])->pluck('status')->all(),
        );
    }

    public function test_reviewer_cannot_offer_a_previously_rejected_slot_again(): void
    {
        [$talent, $interview] = $this->createScheduledInterview();
        $rejectedStart = $interview->slots->firstOrFail()->starts_at->toISOString();
        $this->talentWorkflow->rejectAllSlots($talent, 'These times do not work for me.');

        try {
            $this->adminWorkflow->replaceInterviewSlots($interview->application_id, [
                'slots' => [
                    ['mode' => 'online', 'start' => $rejectedStart],
                    ['mode' => 'online', 'start' => now()->addDays(7)->startOfHour()->toISOString()],
                ],
            ], $this->reviewer);
            $this->fail('A previously rejected interview time was offered again.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                [__('talents.review.previously_offered_slots')],
                $exception->errors()['slots'],
            );
        }

        $this->assertSame(2, $interview->slots()
            ->where('status', InterviewSlotStatusEnum::REJECTED_BY_TALENT->value)
            ->count());
        $this->assertSame(0, $interview->slots()
            ->where('status', InterviewSlotStatusEnum::AVAILABLE->value)
            ->count());
    }

    public function test_reviewer_can_reschedule_a_confirmed_interview_and_replace_interviewers(): void
    {
        [$talent, $interview] = $this->createScheduledInterview();
        $selected = $interview->slots->firstOrFail();
        $this->talentWorkflow->selectSlot($talent, $selected->id);
        $replacementReviewer = $this->createReviewer('replacement-reviewer@example.test');
        $replacementStart = now()->addDays(5)->startOfHour();

        $rescheduled = $this->adminWorkflow->replaceInterviewSlots($interview->application_id, [
            'interviewer_admin_ids' => [$replacementReviewer->id],
            'slots' => [
                ['mode' => 'online', 'start' => $replacementStart->toISOString()],
                ['mode' => 'online', 'start' => $replacementStart->copy()->addHours(2)->toISOString()],
            ],
        ], $this->reviewer);

        $this->assertSame(InterviewStatusEnum::AWAITING_SLOT_SELECTION, $rescheduled->status);
        $this->assertNull($rescheduled->google_calendar_event_id);
        $this->assertNull($rescheduled->meeting_url);
        $this->assertSame([$replacementReviewer->id], $rescheduled->admins->pluck('id')->all());
        $this->assertSame(['calendar-event-1'], $this->calendar->deletedEventIds);
        $this->assertDatabaseHas('interview_slots', [
            'id' => $selected->id,
            'status' => InterviewSlotStatusEnum::CANCELLED->value,
        ]);
        $this->assertSame(2, $rescheduled->slots()
            ->where('status', InterviewSlotStatusEnum::AVAILABLE->value)
            ->count());
        $this->assertDatabaseHas('talent_applications', [
            'id' => $interview->application_id,
            'status' => TalentApplicationStatusEnum::INTERVIEW_REQUIRED->value,
        ]);
    }

    public function test_talent_cannot_reject_offered_slots_more_than_twice(): void
    {
        [$talent, $interview] = $this->createScheduledInterview();
        $this->talentWorkflow->rejectAllSlots($talent, 'The first offered times do not work for me.');

        $this->offerReplacementSlot($interview, 4);
        $second = $this->talentWorkflow->rejectAllSlots($talent, 'The replacement time does not work for me.');
        $this->assertSame(2, $second->slot_rejection_count);

        $this->offerReplacementSlot($interview, 6);

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage(__('talents.interview.slot_rejection_limit_reached'));
        $this->talentWorkflow->rejectAllSlots($talent, 'A third rejection must not be accepted.');
    }

    public function test_talent_can_cancel_a_confirmed_interview_only_once(): void
    {
        [$talent, $interview] = $this->createScheduledInterview();
        $selected = $interview->slots->first();
        $this->talentWorkflow->selectSlot($talent, $selected->id);

        $cancelled = $this->talentWorkflow->cancelConfirmedSlot($talent);

        $this->assertSame(InterviewStatusEnum::AWAITING_NEW_SLOTS, $cancelled->status);
        $this->assertNotNull($cancelled->talent_reschedule_used_at);
        $this->assertNull($cancelled->meeting_url);
        $this->assertSame(['calendar-event-1'], $this->calendar->deletedEventIds);
        $this->assertDatabaseHas('interview_slots', [
            'id' => $selected->id,
            'status' => InterviewSlotStatusEnum::CANCELLED->value,
        ]);
        $this->assertDatabaseHas('talent_applications', [
            'id' => $interview->application_id,
            'status' => TalentApplicationStatusEnum::INTERVIEW_REQUIRED->value,
        ]);

        $this->expectException(ConflictHttpException::class);
        $this->talentWorkflow->cancelConfirmedSlot($talent);
    }

    public function test_a_confirmed_interview_that_passes_without_starting_is_cancelled_and_can_be_rescheduled(): void
    {
        [$talent, $interview] = $this->createScheduledInterview();
        $selected = $interview->slots->firstOrFail();
        $confirmed = $this->talentWorkflow->selectSlot($talent, $selected->id);
        $selected->update([
            'starts_at' => now()->subHours(2),
            'ends_at' => now()->subHour(),
        ]);

        $cancelled = app(InterviewStateSynchronizer::class)->synchronize($confirmed);

        $this->assertSame(InterviewStatusEnum::CANCELLED, $cancelled->status);
        $this->assertSame('calendar-event-1', $cancelled->google_calendar_event_id);
        $this->assertSame('https://meet.google.com/demo-room', $cancelled->meeting_url);
        $this->assertDatabaseHas('interview_slots', [
            'id' => $selected->id,
            'status' => InterviewSlotStatusEnum::CANCELLED->value,
        ]);
        $this->assertDatabaseHas('talent_applications', [
            'id' => $interview->application_id,
            'status' => TalentApplicationStatusEnum::INTERVIEW_REQUIRED->value,
        ]);
        $this->assertDatabaseHas('talent_application_events', [
            'application_id' => $interview->application_id,
            'action' => 'interview_cancelled',
        ]);

        $nextStart = now()->addDays(2)->startOfHour();
        $nextRound = $this->adminWorkflow->scheduleInterview($interview->application_id, [
            'type' => 'technical',
            'interviewer_admin_ids' => [$this->reviewer->id],
            'slots' => [
                ['mode' => 'online', 'start' => $nextStart->toISOString()],
                ['mode' => 'online', 'start' => $nextStart->copy()->addHours(2)->toISOString()],
            ],
        ], $this->reviewer);

        $this->assertSame(2, $nextRound->round_number);
        $this->assertSame(InterviewStatusEnum::AWAITING_SLOT_SELECTION, $nextRound->status);
        $this->assertCount(2, $nextRound->slots);
    }

    /** @return array{Talent, Interview} */
    private function createScheduledInterview(?string $meetingUrl = null): array
    {
        $user = User::query()->create([
            'first_name' => 'Talent',
            'last_name' => 'Person',
            'email' => 'talent'.Talent::query()->count().'@example.test',
            'password' => 'Password123!',
            'type' => PortalTypeEnum::TALENT,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $talent = Talent::query()->create(['user_id' => $user->id]);
        $application = TalentApplication::query()->create([
            'talent_id' => $talent->id,
            'status' => TalentApplicationStatusEnum::SUBMITTED,
            'submitted_at' => now(),
            'submission_snapshot' => ['user' => ['email' => $user->email]],
            'profile_completion_at_submission' => 100,
            'snapshot_version' => 1,
            'snapshot_captured_at' => now(),
        ]);

        $this->adminWorkflow->startReview($application->id, $this->reviewer);
        $this->adminWorkflow->saveEvaluation($application->id, [
            'technical_skills_rating' => 4,
            'communication_skills_rating' => 4,
            'problem_solving_rating' => 4,
            'soft_skills_rating' => 4,
            'tips' => [],
        ], $this->reviewer);
        $start = now()->addDays(2)->startOfHour();
        $interview = $this->adminWorkflow->scheduleInterview($application->id, [
            'type' => 'technical',
            'interviewer_admin_ids' => [$this->reviewer->id],
            'meeting_url' => $meetingUrl,
            'slots' => [
                ['mode' => 'online', 'start' => $start->toISOString()],
                ['mode' => 'online', 'start' => $start->copy()->addHours(2)->toISOString()],
            ],
        ], $this->reviewer);

        return [$talent->load('user'), $interview];
    }

    private function createReviewer(string $email = 'reviewer@example.test'): Admin
    {
        $user = User::query()->create([
            'first_name' => 'Review',
            'last_name' => 'Admin',
            'email' => $email,
            'password' => 'Password123!',
            'type' => PortalTypeEnum::ADMIN,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $user->syncRoles([
            Role::query()->where('name', 'reviewer')->where('portal', PortalTypeEnum::ADMIN->value)->firstOrFail(),
        ]);

        return Admin::query()->create(['user_id' => $user->id]);
    }

    private function offerReplacementSlot(Interview $interview, int $daysFromNow): void
    {
        $this->adminWorkflow->replaceInterviewSlots($interview->application_id, [
            'slots' => [
                [
                    'mode' => 'online',
                    'start' => now()->addDays($daysFromNow)->startOfHour()->toISOString(),
                ],
                [
                    'mode' => 'online',
                    'start' => now()->addDays($daysFromNow)->startOfHour()->addHours(2)->toISOString(),
                ],
            ],
        ], $this->reviewer);
    }
}

class FakeInterviewCalendarGateway implements InterviewCalendarGatewayInterface
{
    public bool $unavailable = false;

    /** @var array<int, int> */
    public array $createdSlots = [];

    /** @var array<int, string> */
    public array $deletedEventIds = [];

    public function createOnlineMeeting(
        InterviewSlot $slot,
        string $summary,
        array $attendeeEmails,
    ): CalendarMeetingData {
        if ($this->unavailable) {
            throw new ServiceUnavailableHttpException(null, 'Google Calendar is unavailable.');
        }

        $this->createdSlots[] = $slot->id;

        return new CalendarMeetingData(
            'calendar-event-'.count($this->createdSlots),
            'https://meet.google.com/demo-room',
        );
    }

    public function deleteEvent(string $eventId): void
    {
        $this->deletedEventIds[] = $eventId;
    }
}
