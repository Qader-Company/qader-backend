<?php

namespace Tests\Unit;

use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationScreenStateEnum;
use App\Modules\V1\TalentApplications\Presentation\Support\TalentApplicationScreenMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TalentApplicationScreenMessageTest extends TestCase
{
    #[DataProvider('states')]
    public function test_every_screen_state_has_a_localized_message(
        TalentApplicationScreenStateEnum $state,
        string $type,
    ): void {
        app()->setLocale('en');
        $english = TalentApplicationScreenMessage::for($state);

        app()->setLocale('ar');
        $arabic = TalentApplicationScreenMessage::for($state);

        $this->assertSame($state->value, $english['key']);
        $this->assertSame($type, $english['type']);
        $this->assertNotSame('', $english['title']);
        $this->assertNotSame('', $english['message']);
        $this->assertNotSame($english['title'], $arabic['title']);
        $this->assertNotSame($english['message'], $arabic['message']);
    }

    public static function states(): array
    {
        return [
            'under review' => [TalentApplicationScreenStateEnum::UNDER_REVIEW, 'info'],
            'rejected' => [TalentApplicationScreenStateEnum::REJECTED, 'error'],
            'slot required' => [TalentApplicationScreenStateEnum::INTERVIEW_SLOT_REQUIRED, 'info'],
            'awaiting new slots' => [TalentApplicationScreenStateEnum::AWAITING_NEW_INTERVIEW_SLOTS, 'error'],
            'interview confirmed' => [TalentApplicationScreenStateEnum::INTERVIEW_CONFIRMED, 'success'],
            'interview in progress' => [TalentApplicationScreenStateEnum::INTERVIEW_IN_PROGRESS, 'info'],
            'interview completed' => [TalentApplicationScreenStateEnum::INTERVIEW_COMPLETED, 'info'],
            'interview cancelled' => [TalentApplicationScreenStateEnum::INTERVIEW_CANCELLED, 'error'],
            'accepted' => [TalentApplicationScreenStateEnum::ACCEPTED, 'success'],
            'blacklisted' => [TalentApplicationScreenStateEnum::BLACKLISTED, 'error'],
        ];
    }
}
