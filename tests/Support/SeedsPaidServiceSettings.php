<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

trait SeedsPaidServiceSettings
{
    private function seedPaidServiceSettings(array $overrides = []): void
    {
        $values = array_replace([
            'qader_expert_opinion_price' => 250,
            'qader_expert_opinion_currency' => 'EGP',
            'detailed_rejection_feedback_price' => 100,
            'detailed_rejection_feedback_currency' => 'EGP',
            'detailed_rejection_feedback_skips_reapply_waiting_period' => false,
            'profile_expert_review_price' => 10,
            'profile_expert_review_currency' => 'USD',
            'qader_expert_opinion_payment_required' => false,
            'detailed_rejection_feedback_payment_required' => false,
            'profile_expert_review_payment_required' => false,
        ], $overrides);

        foreach ($values as $name => $value) {
            DB::table('settings')->updateOrInsert(
                ['group' => 'paid_services', 'name' => $name],
                ['payload' => json_encode($value), 'locked' => false],
            );
        }
    }
}
