<?php

namespace App\Support\Security;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ApiKeyAccessEventPruner
{
    private const BATCH_SIZE = 1000;

    public function prune(): int
    {
        $retentionDays = (int) config('security.api_key_access_log.retention_days', 30);

        if ($retentionDays < 1) {
            return 0;
        }

        $cutoff = CarbonImmutable::now()->subDays($retentionDays);
        $deleted = 0;

        do {
            $ids = DB::table('api_key_access_events')
                ->where('created_at', '<', $cutoff)
                ->orderBy('id')
                ->limit(self::BATCH_SIZE)
                ->pluck('id');

            $batchDeleted = $ids->isEmpty()
                ? 0
                : DB::table('api_key_access_events')->whereIn('id', $ids)->delete();

            $deleted += $batchDeleted;
        } while ($batchDeleted === self::BATCH_SIZE);

        return $deleted;
    }
}
