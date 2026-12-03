<?php

namespace App\Providers;

use App\Contracts\GoldPriceProvider;
use App\Contracts\PriceAlertMailer;
use App\Services\Mailer;
use App\Services\MockGoldPriceProvider;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(GoldPriceProvider::class, MockGoldPriceProvider::class);
        $this->app->bind(PriceAlertMailer::class, Mailer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {

    }
}
