<?php

namespace App\Modules\V1\TalentApplications\Presentation\Support;

use App\Modules\V1\TalentApplications\Domain\ValueObjects\TalentApplicationScreenStateEnum;

class TalentApplicationScreenMessage
{
    /** @return array{key: string, type: string, title: string, message: string} */
    public static function for(TalentApplicationScreenStateEnum $state): array
    {
        return [
            'key' => $state->value,
            'type' => self::type($state),
            'title' => __("talents.application.screen_messages.{$state->value}.title"),
            'message' => __("talents.application.screen_messages.{$state->value}.message"),
        ];
    }

    private static function type(TalentApplicationScreenStateEnum $state): string
    {
        return match ($state) {
            TalentApplicationScreenStateEnum::ACCEPTED,
            TalentApplicationScreenStateEnum::INTERVIEW_CONFIRMED => 'success',

            TalentApplicationScreenStateEnum::UNDER_REVIEW,
            TalentApplicationScreenStateEnum::QUIZ_REQUIRED,
            TalentApplicationScreenStateEnum::INTERVIEW_SLOT_REQUIRED,
            TalentApplicationScreenStateEnum::INTERVIEW_IN_PROGRESS,
            TalentApplicationScreenStateEnum::INTERVIEW_COMPLETED => 'info',

            TalentApplicationScreenStateEnum::AWAITING_NEW_INTERVIEW_SLOTS,
            TalentApplicationScreenStateEnum::REJECTED,
            TalentApplicationScreenStateEnum::INTERVIEW_CANCELLED,
            TalentApplicationScreenStateEnum::BLACKLISTED => 'error',
        };
    }
}
