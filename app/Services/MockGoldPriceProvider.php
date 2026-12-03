<?php

namespace App\Services;

use App\Contracts\GoldPriceProvider;
use Illuminate\Support\Facades\Cache;

class MockGoldPriceProvider implements GoldPriceProvider
{
    private const CACHE_KEY = 'mock_gold_price';

    private const START_PRICE = 25_000_000;

    private const MAX_STEP = 200_000;

    public function current(): int
    {
        return Cache::lock(self::CACHE_KEY.':lock', 10)->block(5, function (): int {
            $price = Cache::get(self::CACHE_KEY, self::START_PRICE);
            $step = random_int(-self::MAX_STEP, self::MAX_STEP);
            $price = max(1, $price + $step);

            Cache::forever(self::CACHE_KEY, $price);

            return $price;
        });
    }
}
