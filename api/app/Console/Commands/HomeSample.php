<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\MarketController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Every minute: stores the general index so the home page can draw its day.
 * Every half hour: each company's 52-week high and low, from its candles.
 */
class HomeSample extends Command
{
    protected $signature = 'home:sample {--ranges : refresh the 52-week ranges now}';

    protected $description = 'Sample the general index and refresh the 52-week price ranges for the home page';

    public function handle(): int
    {
        $index = app(MarketController::class)->index()->getData(true)['index']['value'] ?? null;
        if ($index !== null) {
            DB::insert("INSERT INTO index_points (at, value) VALUES (date_trunc('minute', now()), ?) ON CONFLICT (at) DO UPDATE SET value = EXCLUDED.value", [$index]);
        }
        DB::delete("DELETE FROM index_points WHERE at < now() - interval '400 days'");

        $stale = DB::table('company_ranges')->max('updated_at');
        if ($this->option('ranges') || $stale === null || strtotime((string) $stale) < time() - 1800) {
            DB::statement(<<<'SQL'
                INSERT INTO company_ranges (company_id, low, high, updated_at)
                SELECT company_id, min(low), max(high), now() FROM candles
                WHERE interval = '1m' AND bucket > now() - interval '52 weeks'
                GROUP BY company_id
                ON CONFLICT (company_id) DO UPDATE SET low = EXCLUDED.low, high = EXCLUDED.high, updated_at = now()
                SQL);
        }

        return self::SUCCESS;
    }
}
