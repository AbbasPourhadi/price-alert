<?php

namespace App\Services;

use App\Contracts\PriceAlertMailer;
use Illuminate\Support\Facades\Log;

class Mailer implements PriceAlertMailer
{
    public function send(
        string $email,
        int $targetPrice,
        int $triggerPrice,
        int $outboxId,
        int $userId,
    ): void {
        Log::info('Price alert email simulated', [
            'outbox_id' => $outboxId,
            'user_id' => $userId,
            'email' => $email,
            'target_price' => $targetPrice,
            'trigger_price' => $triggerPrice,
        ]);
    }
}
