<?php

namespace App\Console\Commands;

use App\Contracts\GoldPriceProvider;
use App\Services\AlertMatchingService;
use Illuminate\Console\Command;
use Throwable;

class WatchGoldPrice extends Command
{
    protected $signature = 'alerts:watch';

    protected $description = 'Fetch one gold price and process crossed alerts';

    public function handle(GoldPriceProvider $provider, AlertMatchingService $matcher): int
    {
        try {
            $price = $provider->current();
        } catch (Throwable $exception) {
            report($exception);
            $this->warn('Price fetch failed. Tick skipped.');

            return self::SUCCESS;
        }

        $matcher->process($price);

        return self::SUCCESS;
    }
}
