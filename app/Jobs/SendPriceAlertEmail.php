<?php

namespace App\Jobs;

use App\Contracts\PriceAlertMailer;
use App\Repositories\AlertOutboxRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

class SendPriceAlertEmail implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const SEND_LOCK_SECONDS = 60;

    public int $timeout = 30;

    public int $tries = 5;

    public int $backoff = 10;

    public int $uniqueFor = 600;

    public function __construct(public readonly int $outboxId)
    {
        $this->onConnection('redis');
        $this->onQueue('alerts');
    }

    public function uniqueId(): string
    {
        return (string) $this->outboxId;
    }

    public function handle(AlertOutboxRepository $outboxRepo, PriceAlertMailer $mailer): void
    {
        $lock = Cache::lock("price-alert:send:{$this->outboxId}", self::SEND_LOCK_SECONDS);
        if (! $lock->get()) {
            return;
        }

        try {
            $row = $outboxRepo->findUnsent($this->outboxId);
            if ($row === null) {
                return;
            }

            $mailer->send(
                email: $row->email,
                targetPrice: $row->target_price,
                triggerPrice: $row->trigger_price,
                outboxId: $row->id,
                userId: $row->user_id,
            );

            $outboxRepo->markSent($row->id);
        } finally {
            $lock->release();
        }
    }
}
