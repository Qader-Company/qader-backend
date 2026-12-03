<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add(
            'paid_services.detailed_rejection_feedback_skips_reapply_waiting_period',
            false,
        );
    }
};
