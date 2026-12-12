<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Order entry and cancels: fast enough for one-click trading, slow
        // enough that one account cannot flood the book.
        // Chat: a message every few seconds is conversation, more is flooding.
        \Laravel\Sanctum\Sanctum::usePersonalAccessTokenModel(\App\Models\AccessToken::class);

        RateLimiter::for('chat', fn (Request $request) => Limit::perMinute(20)->by('chat:'.$request->user()?->id));
        RateLimiter::for('forum', fn (Request $request) => Limit::perMinute(6)->by('forum:'.$request->user()?->id));
        RateLimiter::for('uploads', fn (Request $request) => [
            Limit::perMinute(10)->by('uploads-m:'.$request->user()?->id),
            Limit::perHour(60)->by('uploads-h:'.$request->user()?->id),
        ]);

        RateLimiter::for('orders', fn (Request $request) => [
            Limit::perSecond(20)->by('orders-s:'.$request->user()?->id),
            Limit::perMinute(600)->by('orders-m:'.$request->user()?->id),
        ]);
    }
}
