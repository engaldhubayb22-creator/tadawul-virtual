<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * One-time switch of the market onto the real Saudi exchange: every company
 * that was trading on the last real day is listed, each with its full daily
 * price history, and the virtual market carries on from the real closing
 * prices. From then on the site and the real market part ways.
 *
 * Run with the engine and the bots stopped: this empties the order books.
 */
class RealHistory
{
    public const FLAG = 'real_history_loaded';

    /** The general index starts where the real one closed. Value x 100. */
    private const REAL_INDEX_CLOSE = 1014593;

    private const ISSUED = 50_000_000;

    private const FREE_FLOAT = 11_000_000;

    /** Shares each bot gets in a newly listed company, as in the first seeding. */
    private const BOT_SHARES = ['mm-bot' => 10_000_000, 'noise-bot' => 1_000_000];

    public static function done(): bool
    {
        return Ledger::setting(self::FLAG) !== null;
    }

    private static function path(string $file): string
    {
        return database_path('history/'.$file);
    }

    /** @return array{companies: int, added: int, bars: int, last_day: string} */
    public static function load(?string $bars = null, ?string $list = null, ?callable $say = null): array
    {
        $say ??= fn (string $line) => null;
        $bars ??= self::path('saudi-daily.csv.gz');
        $list = json_decode(file_get_contents($list ?? self::path('saudi-companies.json')), true);
        $tz = (string) (Ledger::setting('market_timezone') ?: 'Asia/Riyadh');

        return DB::transaction(function () use ($bars, $list, $tz, $say) {
            // One load at a time, and never a second one after the first.
            DB::statement('SELECT pg_advisory_xact_lock(20261210)');
            if (self::done()) {
                return ['companies' => 0, 'added' => 0, 'bars' => 0, 'last_day' => (string) Ledger::setting(self::FLAG)];
            }
            // Fail rather than wait for ever behind someone else's lock.
            DB::statement("SET LOCAL lock_timeout = '120s'");
            $say('releasing what open orders hold');
            // 1. Every open order disappears with the old market: hand back
            //    the cash and the shares they were holding.
            $held = DB::select("
                SELECT user_id, sum(reserved_amount) AS amount FROM orders
                WHERE status IN ('new', 'open', 'partial') AND reserved_amount > 0 GROUP BY user_id");
            foreach ($held as $h) {
                $reserved = Ledger::account((int) $h->user_id, 'reserved');
                $amount = min((int) $h->amount, (int) DB::table('ledger_accounts')->where('id', $reserved)->value('balance'));
                Ledger::move($reserved, Ledger::account((int) $h->user_id, 'cash'), $amount, 'market_restart', (int) $h->user_id);
            }
            $say('emptying the old market');
            DB::statement('TRUNCATE trades, orders, candles, daily_stats, maker_bars, maker_days, maker_state, maker_market, maker_alerts');
            DB::update('UPDATE positions SET reserved_qty = pledged_qty WHERE reserved_qty <> pledged_qty');

            $say('listing the companies');
            // 2. The companies. Ones already listed keep their name, shares
            //    and holders, and move to the real price.
            $known = DB::table('companies')->pluck('id', 'symbol')->all();
            $added = 0;
            foreach ($list as $i => $c) {
                if (isset($known[$c['symbol']])) {
                    DB::table('companies')->where('id', $known[$c['symbol']])->update(['ref_price' => $c['close']]);

                    continue;
                }
                $known[$c['symbol']] = DB::table('companies')->insertGetId([
                    'symbol' => $c['symbol'], 'name' => $c['name'], 'shares_outstanding' => self::ISSUED,
                    'founder_shares' => self::ISSUED - self::FREE_FLOAT, 'tick_size' => 1, 'ref_price' => $c['close'],
                    // Virtual fundamentals, spread the way the first companies were.
                    'equity' => intdiv(self::ISSUED * $c['close'] * 100, 180 + 20 * ($i % 5)),
                    'net_income' => intdiv(self::ISSUED * $c['close'], 14 + 2 * ($i % 6)),
                ]);
                $added++;
            }
            Sectors::fill();
            foreach (self::BOT_SHARES as $alias => $shares) {
                DB::insert('
                    INSERT INTO positions (user_id, company_id, qty, cost_total)
                    SELECT u.id, c.id, ?, ? * c.ref_price FROM users u, companies c
                    WHERE u.alias = ? AND c.symbol = ANY(?)
                    ON CONFLICT (user_id, company_id) DO NOTHING',
                    [$shares, $shares, $alias, '{'.implode(',', array_column($list, 'symbol')).'}']);
            }

            // 3. The price history: one bar per real trading day, stored at
            //    noon so it falls on the same day in any chart.
            $say('loading the daily bars');
            $count = 0;
            $lastDay = '';
            $batch = [];
            $flush = function () use (&$batch, $tz) {
                if ($batch) {
                    DB::insert("INSERT INTO candles (company_id, interval, bucket, open, high, low, close, volume)
                        SELECT c, '1m', (d::date + time '12:00') AT TIME ZONE ?, o, h, l, cl, v
                        FROM (VALUES ".implode(',', $batch).') x (c, d, o, h, l, cl, v)', [$tz]);
                    $batch = [];
                }
            };
            $recent = [];   // the last sessions of each company, for the daily table
            $in = gzopen($bars, 'rb');
            while (($line = fgets($in)) !== false) {
                [$symbol, $day, $o, $h, $l, $cl, $v] = explode(',', trim($line));
                if (! isset($known[$symbol]) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                    continue;
                }
                $id = (int) $known[$symbol];
                $batch[] = sprintf("(%d,'%s',%d,%d,%d,%d,%d)", $id, $day, $o, $h, $l, $cl, $v);
                $recent[$id][] = [$day, (int) $o, (int) $cl, (int) $v];
                if (count($recent[$id]) > 31) {
                    array_shift($recent[$id]);
                }
                $lastDay = max($lastDay, $day);
                if (++$count % 4000 === 0) {
                    $flush();
                    if ($count % 200000 === 0) {
                        $say("$count bars");
                    }
                }
            }
            gzclose($in);
            $flush();

            // 4. The last month of sessions, which the engine reads for
            //    yesterday's close and the maker for runs of rising days.
            foreach ($recent as $id => $days) {
                $rows = [];
                foreach ($days as $n => [$day, $open, $close, $volume]) {
                    if ($n === 0 && count($days) > 1) {
                        continue;   // only there to give the next day its previous close
                    }
                    $prev = $n > 0 ? $days[$n - 1][2] : $open;
                    $rows[] = ['company_id' => $id, 'trade_date' => $day, 'prev_close' => $prev, 'close' => $close, 'volume' => $volume,
                        'low_limit' => min($prev, intdiv($prev * 9000 + 9999, 10000)), 'high_limit' => max($prev, intdiv($prev * 11000, 10000))];
                }
                DB::table('daily_stats')->insert($rows);
            }

            foreach ([self::FLAG => $lastDay, 'index_base' => self::REAL_INDEX_CLOSE] as $key => $value) {
                DB::statement('INSERT INTO settings (key, value) VALUES (?, ?::jsonb)
                    ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()', [$key, json_encode($value)]);
            }

            return ['companies' => count($list), 'added' => $added, 'bars' => $count, 'last_day' => $lastDay];
        });
    }
}
