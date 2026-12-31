<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('talent_evaluation.quiz_max_questions', 20);
        $this->migrator->add('talent_evaluation.quiz_duration_minutes', 30);
        $this->migrator->add('paid_services.qader_expert_opinion_payment_required', false);
        $this->migrator->add('paid_services.detailed_rejection_feedback_payment_required', false);
        $this->migrator->add('paid_services.profile_expert_review_payment_required', false);
    }

    public function down(): void
    {
        $this->migrator->delete('talent_evaluation.quiz_max_questions');
        $this->migrator->delete('talent_evaluation.quiz_duration_minutes');
        $this->migrator->delete('paid_services.qader_expert_opinion_payment_required');
        $this->migrator->delete('paid_services.detailed_rejection_feedback_payment_required');
        $this->migrator->delete('paid_services.profile_expert_review_payment_required');
    }
};
