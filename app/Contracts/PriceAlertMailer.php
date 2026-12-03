<?php

namespace App\Contracts;

interface PriceAlertMailer
{
    public function send(
        string $email,
        int $targetPrice,
        int $triggerPrice,
        int $outboxId,
        int $userId,
    ): void;
}
