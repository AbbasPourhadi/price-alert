<?php

namespace App\Console\Commands;

use App\Repositories\AlertOutboxRepository;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class CleanupSentOutbox extends Command
{
    protected $signature = 'alerts:cleanup-outbox';

    protected $description = 'Delete notifications completed more than seven days ago';

    public function handle(AlertOutboxRepository $outbox): int
    {
        $cutoff = CarbonImmutable::now('UTC')->subDays(7);
        $limit = config('alerts.batch_size');

        do {
            $deleted = $outbox->deleteSentBefore($cutoff, $limit);
        } while ($deleted === $limit);

        return self::SUCCESS;
    }
}
