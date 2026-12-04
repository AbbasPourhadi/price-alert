<?php

namespace App\Repositories;

use App\Enums\AlertDirection;
use App\Models\Alert;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AlertRepository
{
    public function create(array $params): Alert
    {
        return Alert::create($params);
    }

    public function listForUser(int $userId): Collection
    {
        $now = Alert::formatExpiry(CarbonImmutable::now('UTC'));

        return Alert::query()
            ->where('user_id', $userId)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->orderByDesc('id')
            ->get();
    }

    public function deleteForUser(int $userId, int $alertId): bool
    {
        return Alert::query()
            ->where('user_id', $userId)
            ->whereKey($alertId)
            ->delete() > 0;
    }

    public function latestId(): int
    {
        return (int) Alert::query()->max('id');
    }

    public function transaction(Closure $callback): mixed
    {
        return DB::transaction($callback);
    }

    public function deleteExpiredBatch(CarbonImmutable $now, int $limit): int
    {
        return Alert::query()
            ->where('expires_at', '<=', Alert::formatExpiry($now))
            ->orderBy('id')
            ->limit($limit)
            ->delete();
    }

    public function claimCrossed(int $price, int $limit, int $latestId, CarbonImmutable $tickTime): Collection
    {
        $expiryCutoff = Alert::formatExpiry($tickTime);

        $up = Alert::query()
            ->has('user')
            ->where('direction', AlertDirection::Up->value)
            ->where('target_price', '<=', $price)
            ->where('id', '<=', $latestId)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $expiryCutoff))
            ->orderBy('target_price')->orderBy('id')
            ->limit($limit)
            ->lock('FOR UPDATE SKIP LOCKED')
            ->get();

        $claimed = $up;
        $remaining = $limit - $up->count();
        if ($remaining > 0) {
            $down = Alert::query()
                ->has('user')
                ->where('direction', AlertDirection::Down->value)
                ->where('target_price', '>=', $price)
                ->where('id', '<=', $latestId)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $expiryCutoff))
                ->orderBy('target_price')->orderBy('id')
                ->limit($remaining)
                ->lock('FOR UPDATE SKIP LOCKED')
                ->get();

            $claimed = $up->concat($down);
        }

        if ($claimed->isNotEmpty()) {
            Alert::query()->whereKey($claimed->modelKeys())->delete();
        }

        return $claimed->load('user:id,email');
    }
}
