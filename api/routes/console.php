<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Margin calls and liquidations. Needs `php artisan schedule:work` (or cron) running.
\Illuminate\Support\Facades\Schedule::command('margin:check')->everyMinute()->withoutOverlapping();

// The market maker's analysis and plan. In shadow mode it places no orders.
\Illuminate\Support\Facades\Schedule::command('maker:analyze')->everyFiveMinutes()->withoutOverlapping();

// Closing the trading day by hand, when the admin asked for it.
\Illuminate\Support\Facades\Schedule::command('market:roll-day')->everyMinute()->withoutOverlapping();

// The bots' dead orders, removed a slice at a time so the table stays small.
\Illuminate\Support\Facades\Schedule::command('orders:prune')->everyMinute()->withoutOverlapping();

// Commands the engine has finished with, dropped from its Redis stream.
\Illuminate\Support\Facades\Schedule::command('queue:trim')->everyMinute()->withoutOverlapping();

// What each member is worth, kept per day for the daily to yearly gains lists.
\Illuminate\Support\Facades\Schedule::command('networth:snapshot')->everyTenMinutes()->withoutOverlapping();

// General assemblies: count the votes at the meeting, record the entitled
// holders, add bonus shares and pay dividends on their day.
\Illuminate\Support\Facades\Schedule::command('assemblies:run')->everyMinute()->withoutOverlapping();

// Home page: the index sampled every minute, 52-week ranges every half hour.
\Illuminate\Support\Facades\Schedule::command('home:sample')->everyMinute()->withoutOverlapping();
