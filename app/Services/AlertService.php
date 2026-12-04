<?php

namespace App\Services;

use App\Contracts\GoldPriceProvider;
use App\Enums\AlertDirection;
use App\Jobs\SendPriceAlertEmail;
use App\Models\Alert;
use App\Repositories\AlertOutboxRepository;
use App\Repositories\AlertRepository;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;

class AlertService
{
    public function __construct(
        private readonly AlertRepository $alertRepo,
        private readonly GoldPriceProvider $provider,
        private readonly AlertOutboxRepository $outboxRepo,
    ) {}

    public function create(int $userId, $request): Alert
    {
        $target = (int) $request->validated('target_price');
        $expiresAt = $request->validated('expires_at');
        $direction = AlertDirection::fromPrices($this->provider->current(), $target);

        $params = [
            'user_id' => $userId,
            'target_price' => $target,
            'direction' => $direction,
            'expires_at' => $expiresAt,
        ];

        return $this->alertRepo->create($params);
    }

    public function list(int $userId): Collection
    {
        return $this->alertRepo->listForUser($userId);
    }

    public function delete(int $userId, Alert $alert): void
    {
        if (! $this->alertRepo->deleteForUser($userId, $alert->id)) {
            throw new ModelNotFoundException;
        }
    }

    public function deleteExpiredAlerts(): int
    {
        $now = CarbonImmutable::now('UTC');
        $total = 0;
        do {
            $count = $this->alertRepo->deleteExpiredBatch($now, config('alerts.batch_size'));
            $total += $count;
        } while ($count > 0);

        return $total;
    }

    public function dispatchPending(): int
    {
        $total = 0;

        do {
            $ids = $this->outboxRepo->transaction(function () {
                $rows = $this->outboxRepo->claimUndispatched(config('alerts.batch_size'));

                foreach ($rows as $row) {
                    SendPriceAlertEmail::dispatch($row->id)->beforeCommit();
                }

                $ids = $rows->pluck('id')->all();
                $this->outboxRepo->markDispatched($ids);

                return $ids;
            });

            $total += count($ids);
        } while ($ids !== []);

        return $total;
    }
}
