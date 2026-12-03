<?php

namespace App\Enums;

enum AlertDirection: string
{
    case Up = 'up';
    case Down = 'down';

    public static function fromPrices(int $currentPrice, int $targetPrice): self
    {
        return $currentPrice < $targetPrice ? self::Up : self::Down;
    }
}
