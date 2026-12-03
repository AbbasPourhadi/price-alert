<?php

namespace App\Console\Commands;

use App\Services\AlertService;
use Illuminate\Console\Command;

class CleanupExpiredAlerts extends Command
{
    protected $signature = 'alerts:cleanup-expired';

    protected $description = 'Delete expired alerts in batches';

    public function handle(AlertService $alertService): int
    {
        $alertService->deleteExpiredAlerts();

        return self::SUCCESS;
    }
}
