<?php

namespace App\Services;

use App\Contracts\GoldPriceProvider;
use App\Enums\AlertDirection;
use App\Jobs\SendPriceAlertEmail;
use App\Models\Alert;
use App\Repositories\AlertOutboxRepository;
use App\Repositories\AlertRepository;
use Carbon\CarbonImmutable;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Throwable;

class AlertService
{
    public function __construct(
        private readonly AlertRepository $alertRepo,
        private readonly GoldPriceProvider $provider,
        private readonly AlertOutboxRepository $outboxRepo,
        private readonly UniqueLock $uniqueLock,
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
        $afterId = 0;
        $limit = config('alerts.batch_size');

        do {
            [$afterId, $count, $dispatchFailure] = $this->outboxRepo->transaction(function () use ($limit, $afterId) {
                $rows = $this->outboxRepo->claimUndispatched($limit, $afterId);
                $pushed = [];
                $dispatchFailure = null;
                foreach ($rows as $row) {
                    try {
                        if ($this->dispatchIfUnique($row->id)) {
                            $pushed[] = $row->id;
                        }
                    } catch (Throwable $exception) {
                        $dispatchFailure = $exception;
                        break;
                    }
                }

                if ($pushed !== []) {
                    $this->outboxRepo->markDispatched($pushed);
                }

                // Move past locked IDs for this run and retry them on the next schedule.
                return [$rows->last()?->id, count($pushed), $dispatchFailure];
            });

            if ($dispatchFailure !== null) {
                // Redis pushes survive a database rollback. Report the failure after recording successful pushes.
                throw $dispatchFailure;
            }

            $total += $count;
        } while ($afterId !== null);

        return $total;
    }

    private function dispatchIfUnique(int $outboxId): bool
    {
        $job = (new SendPriceAlertEmail($outboxId))->beforeCommit();

        // PendingDispatch silently skips duplicates. Acquire its lock explicitly so we know which rows to mark.
        if (! $this->uniqueLock->acquire($job)) {
            return false;
        }

        try {
            Bus::dispatch($job);
        } catch (Throwable $exception) {
            $this->uniqueLock->release($job);

            throw $exception;
        }

        return true;
    }
}
