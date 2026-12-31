<?php

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

class TalentEvaluationSettings extends Settings
{
    public int $interview_slot_rejection_limit;

    public int $confirmed_interview_reschedule_limit;

    public int $quiz_max_questions = 20;

    public int $quiz_duration_minutes = 30;

    public static function group(): string
    {
        return 'talent_evaluation';
    }
}
