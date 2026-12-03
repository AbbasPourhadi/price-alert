<?php

namespace Tests\Feature;

use App\Contracts\GoldPriceProvider;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class MockGoldPriceProviderTest extends TestCase
{
    public function test_current_updates_and_caches_the_price_in_whole_tomans(): void
    {
        Cache::forget('mock_gold_price');
        $provider = app(GoldPriceProvider::class);
        $previous = 25_000_000;

        for ($i = 0; $i < 20; $i++) {
            $price = $provider->current();
            $this->assertIsInt($price);
            $this->assertLessThanOrEqual(200_000, abs($price - $previous));
            $this->assertSame($price, Cache::get('mock_gold_price'));
            $previous = $price;
        }
    }
}
