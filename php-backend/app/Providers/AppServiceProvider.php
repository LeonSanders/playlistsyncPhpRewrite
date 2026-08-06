<?php

namespace App\Providers;

use App\Services\SpotifyService;
use App\Services\SyncService;
use App\Services\TidalService;
use App\Services\TidalThrottler;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TidalThrottler::class);
        $this->app->singleton(
            SpotifyService::class,
            fn () => new SpotifyService(config('services.spotify'))
        );
        $this->app->singleton(
            TidalService::class,
            fn ($app) => new TidalService(config('services.tidal'), $app->make(TidalThrottler::class))
        );
        $this->app->singleton(SyncService::class);
    }

    public function boot(): void
    {
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));
    }
}
