<?php

namespace App\Console\Commands;

use App\Modules\V1\Currencies\Application\Services\DisplayExchangeRateSyncService;
use Illuminate\Console\Command;
use Throwable;

class SyncDisplayExchangeRatesCommand extends Command
{
    protected $signature = 'currencies:sync-display-rates';

    protected $description = 'Cache the latest USD-based rates used for marketplace display conversion';

    public function handle(DisplayExchangeRateSyncService $service): int
    {
        try {
            $snapshot = $service->sync();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Cached %d %s-based display rates from %s.',
            count($snapshot->rates),
            $snapshot->base,
            $snapshot->provider,
        ));

        return self::SUCCESS;
    }
}
