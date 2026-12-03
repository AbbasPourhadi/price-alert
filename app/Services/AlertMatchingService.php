<?php

namespace App\Services;

use App\Repositories\AlertOutboxRepository;
use App\Repositories\AlertRepository;
use App\Support\MockUser;
use Carbon\CarbonImmutable;

class AlertMatchingService
{
    public function __construct(
        private readonly AlertRepository $alertRepo,
        private readonly AlertOutboxRepository $outboxRepo,
    ) {}

    public function process(int $price): int
    {
        $tickTime = CarbonImmutable::now('UTC');
        $latestId = $this->alertRepo->latestId();
        $total = 0;

        do {
            $count = $this->alertRepo->transaction(function () use ($price, $latestId, $tickTime) {
                $claimed = $this->alertRepo->claimCrossed($price, config('alerts.batch_size'), $latestId, $tickTime);
                $rows = $claimed->map(fn ($alert) => [
                    'user_id' => $alert->user_id,
                    'email' => MockUser::EMAIL,
                    'target_price' => $alert->target_price,
                    'trigger_price' => $price,
                    'created_at' => $tickTime,
                    'updated_at' => $tickTime,
                ])->all();
                $this->outboxRepo->insert($rows);

                return $claimed->count();
            });
            $total += $count;
        } while ($count > 0);

        return $total;
    }
}
