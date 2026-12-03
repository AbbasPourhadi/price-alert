<?php

namespace App\Repositories;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AlertOutboxRepository
{
    public function transaction(Closure $callback): mixed
    {
        return DB::transaction($callback);
    }

    public function insert(array $rows): void
    {
        if ($rows !== []) {
            DB::table('alert_outbox')->insert($rows);
        }
    }

    public function claimUndispatched(int $limit, int $afterId = 0): Collection
    {
        return DB::table('alert_outbox')
            ->where('id', '>', $afterId)
            ->whereNull('dispatched_at')
            ->whereNull('sent_at')
            ->orderBy('id')
            ->limit($limit)
            ->lock('FOR UPDATE SKIP LOCKED')
            ->get();
    }

    public function markDispatched(array $ids): void
    {
        $now = CarbonImmutable::now('UTC');

        DB::table('alert_outbox')
            ->whereIn('id', $ids)
            ->update(['dispatched_at' => $now, 'updated_at' => $now]);
    }

    public function findUnsent(int $id): ?object
    {
        return DB::table('alert_outbox')
            ->where('id', $id)
            ->whereNull('sent_at')
            ->first();
    }

    public function markSent(int $id): void
    {
        $now = CarbonImmutable::now('UTC');

        DB::table('alert_outbox')
            ->where('id', $id)
            ->whereNull('sent_at')
            ->update(['sent_at' => $now, 'updated_at' => $now]);
    }

    public function deleteSentBefore(CarbonImmutable $cutoff, int $limit): int
    {
        return DB::table('alert_outbox')
            ->where('sent_at', '<', $cutoff)
            ->orderBy('sent_at')
            ->orderBy('id')
            ->limit($limit)
            ->delete();
    }
}
