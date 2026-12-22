<?php

use App\Services\Sectors;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Two things the home page needs:
// 1. every company in a sector (see App\Services\Sectors);
// 2. the day's traded value and number of trades per company, kept by the
//    engine next to the day's volume. Today's rows are filled from the trades
//    already made so the totals are right from the first minute.
return new class extends Migration
{
    public function up(): void
    {
        // Give up rather than queue behind a long query: a waiting ALTER blocks every trade.
        DB::unprepared("SET lock_timeout = '20s'");
        DB::unprepared('
            ALTER TABLE daily_stats ADD COLUMN IF NOT EXISTS value BIGINT NOT NULL DEFAULT 0;
            ALTER TABLE daily_stats ADD COLUMN IF NOT EXISTS trades BIGINT NOT NULL DEFAULT 0;
        ');
        DB::unprepared("
            WITH day AS (SELECT max(trade_date) AS d FROM daily_stats),
            tz AS (SELECT COALESCE((SELECT value #>> '{}' FROM settings WHERE key = 'market_timezone'), 'Asia/Riyadh') AS z),
            t AS (
                SELECT company_id, sum(price * qty) AS value, count(*) AS trades
                FROM trades, day, tz
                WHERE day.d IS NOT NULL AND executed_at >= (day.d::timestamp AT TIME ZONE tz.z)
                GROUP BY company_id)
            UPDATE daily_stats s SET value = t.value, trades = t.trades
            FROM t, day WHERE s.company_id = t.company_id AND s.trade_date = day.d AND s.trades = 0;
        ");
        DB::unprepared('SET lock_timeout = 0');
        // The few companies classified before the list existed join the same naming.
        Sectors::fill(null, true);
    }

    public function down(): void {}
};
