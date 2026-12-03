<?php

namespace App\Console\Commands;

use App\Services\AlertService;
use Illuminate\Console\Command;

class DispatchPendingAlerts extends Command
{
    protected $signature = 'alerts:dispatch';

    protected $description = 'Dispatch pending outbox emails';

    public function handle(AlertService $service): int
    {
        $service->dispatchPending();

        return self::SUCCESS;
    }
}
