<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ledger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Read-only market data. These endpoints give the page its first snapshot;
 * after that the page listens to the live feed and applies changes.
 * All prices are integers in halalas.
 */
class MarketController extends Controller
{
    public function index(): JsonResponse
    {
        $rows = DB::select(<<<'SQL'
            SELECT c.symbol, c.name, s.name AS sector, c.status, c.tick_size, c.ref_price,
                   c.shares_outstanding, c.founder_shares, c.par_value, c.equity, c.net_income,
                   d.prev_close, d.low_limit, d.high_limit, d.volume, d.value, d.trades,
                   COALESCE(t.price, d.close, d.prev_close) AS last
            FROM companies c
            LEFT JOIN sectors s ON s.id = c.sector_id
            LEFT JOIN LATERAL (
                SELECT * FROM daily_stats WHERE company_id = c.id ORDER BY trade_date DESC LIMIT 1
            ) d ON true
            LEFT JOIN LATERAL (
                SELECT price FROM trades WHERE company_id = c.id AND id > c.price_reset_id ORDER BY id DESC LIMIT 1
            ) t ON true
            WHERE c.status <> 'delisted'
            ORDER BY c.symbol
            SQL);

        $companies = array_map(function ($r) {
            $last = $r->last === null ? null : (int) $r->last;
            $prev = $r->prev_close === null ? null : (int) $r->prev_close;

            return [
                'symbol' => $r->symbol,
                'name' => $r->name,
                'sector' => $r->sector,
                'status' => $r->status,
                'tick_size' => (int) $r->tick_size,
                'last' => $last,
                'prev_close' => $prev,
                'change' => ($last !== null && $prev !== null) ? $last - $prev : null,
                'change_bps' => ($last !== null && $prev) ? intdiv(($last - $prev) * 10000, $prev) : null,
                'low_limit' => $r->low_limit === null ? null : (int) $r->low_limit,
                'high_limit' => $r->high_limit === null ? null : (int) $r->high_limit,
                'volume' => (int) ($r->volume ?? 0),
                'value' => (int) ($r->value ?? 0),
                'trades' => (int) ($r->trades ?? 0),
            ] + self::fundamentals($r, $last);
        }, $rows);

        return response()->json([
            'index' => self::indexOf($companies, null, (int) (Ledger::setting('index_base') ?: 1000000)),
            'index_base' => (int) (Ledger::setting('index_base') ?: 1000000),
            'sectors' => array_map(
                fn ($sector) => ['name' => $sector] + self::indexOf($companies, $sector),
                array_values(array_unique(array_filter(array_column($companies, 'sector'))))
            ),
            'market' => [
                'open' => Ledger::setting('market_open'),
                'close' => Ledger::setting('market_close'),
                'timezone' => Ledger::setting('market_timezone'),
            ],
            // Registered traders, for the site figures on the home page.
            'members' => Cache::remember('site:members', 300, fn () => DB::table('users')
                ->where('role', 'trader')->where('status', 'active')->count()),
            'companies' => $companies,
        ]);
    }

    /**
     * Per-share figures derived from the company's issued shares, equity and
     * income. Ratios are multiplied by 100 (1850 means 18.50).
     */
    private static function fundamentals(object $r, ?int $last): array
    {
        $issued = (int) $r->shares_outstanding;
        $bookValue = intdiv((int) $r->equity, $issued);   // halalas per share
        $eps = intdiv((int) $r->net_income, $issued);

        return [
            'issued_shares' => $issued,
            'free_float' => $issued - (int) $r->founder_shares,
            'par_value' => (int) $r->par_value,
            'capital' => $issued * (int) $r->par_value,
            'market_cap' => $last === null ? null : $issued * $last,
            'book_value' => $bookValue,
            'eps' => $eps,
            'pe' => ($last !== null && $eps > 0) ? intdiv($last * 100, $eps) : null,
            'pb' => ($last !== null && $bookValue > 0) ? intdiv($last * 100, $bookValue) : null,
            'base_price' => (int) $r->ref_price,
        ];
    }

    /**
     * Free-float weighted index: scale x sum(float x last) / sum(float x listing price).
     * The scale is 10,000 unless the index_base setting says otherwise (the
     * general index starts where the real one closed).
     * $sector limits it to one sector.
     *
     * @return array{value:int,change_bps:int} value is multiplied by 100
     */
    private static function indexOf(array $companies, ?string $sector, int $scale = 1000000): array
    {
        $now = $prev = $base = 0;
        foreach ($companies as $c) {
            if ($c['status'] !== 'trading' || $c['last'] === null || ($sector !== null && $c['sector'] !== $sector)) {
                continue;
            }
            $now += $c['free_float'] * $c['last'];
            $prev += $c['free_float'] * ($c['prev_close'] ?? $c['last']);
            $base += $c['free_float'] * $c['base_price'];
        }
        if ($base === 0) {
            return ['value' => $scale, 'change_bps' => 0];
        }

        return [
            'value' => (int) round($now / $base * $scale),
            'change_bps' => $prev > 0 ? (int) round(($now - $prev) / $prev * 10000) : 0,
        ];
    }

    public function depth(string $symbol): JsonResponse
    {
        $company = $this->company($symbol);
        $side = fn (string $side, string $dir) => array_map(
            fn ($r) => ['price' => (int) $r->price, 'qty' => (int) $r->qty, 'orders' => (int) $r->orders],
            DB::select(
                "SELECT price, sum(qty - filled_qty) AS qty, count(*) AS orders
                 FROM orders
                 WHERE company_id = ? AND side = ? AND status IN ('open', 'partial') AND price IS NOT NULL
                 GROUP BY price ORDER BY price $dir LIMIT 10",
                [$company->id, $side]
            )
        );

        return response()->json([
            'symbol' => $company->symbol,
            'bids' => $side('buy', 'DESC'),
            'asks' => $side('sell', 'ASC'),
        ]);
    }

    public function trades(Request $request, string $symbol): JsonResponse
    {
        $company = $this->company($symbol);
        $limit = min(max((int) $request->query('limit', 50), 1), 200);

        $rows = DB::table('trades')->where('company_id', $company->id)
            ->orderByDesc('id')->limit($limit)
            ->get(['id', 'price', 'qty', 'taker_side', 'executed_at']);

        return response()->json(['symbol' => $company->symbol, 'trades' => $rows]);
    }

    /**
     * Executions across the whole market, newest first. With ?after=<id> it
     * returns only trades newer than that id, so a page that is already open
     * can keep itself up to date cheaply.
     */
    public function allTrades(Request $request): JsonResponse
    {
        $limit = min(max((int) $request->query('limit', 100), 1), 300);
        $after = max((int) $request->query('after', 0), 0);

        $rows = DB::table('trades as t')->join('companies as c', 'c.id', '=', 't.company_id')
            ->when($after > 0, fn ($q) => $q->where('t.id', '>', $after))
            ->orderByDesc('t.id')->limit($limit)
            ->get(['t.id', 'c.symbol', 'c.name', 't.price', 't.qty', 't.taker_side', 't.executed_at']);

        return response()->json(['trades' => $rows]);
    }

    /** Chart timeframes: minutes per bar, or a calendar unit. */
    private const INTERVALS = ['1m' => 1, '5m' => 5, '15m' => 15, '30m' => 30, '1h' => 60, '1d' => 'day', '1w' => 'week', '1M' => 'month'];

    /**
     * Candles for the chart, built from the stored one-minute candles. Days
     * from the real exchange are stored as one bar each, so they appear in
     * the daily, weekly and monthly charts and are left out of the intraday
     * ones. ?before= pages further back in time.
     */
    public function candles(Request $request, string $symbol): JsonResponse
    {
        $company = $this->company($symbol);
        $limit = min(max((int) $request->query('limit', 300), 1), 2000);
        $interval = (string) $request->query('interval', '1m');
        $width = self::INTERVALS[$interval] ?? abort(422, 'فاصل زمني غير معروف');
        $tz = (string) Ledger::setting('market_timezone');
        $before = $request->query('before');
        abort_if($before !== null && ! ctype_digit((string) $before), 422, 'قيمة before غير صحيحة');

        // Every member looking at the same chart gets the same bars, and the
        // open bar moves on the page with the live feed: a few seconds of
        // reuse takes this query off the database almost entirely.
        $realDay = Ledger::setting(\App\Services\RealHistory::FLAG);
        $key = "candles:{$company->id}:$interval:$limit:".($before ?? 'now').':'.($realDay ?? '-');

        return response()->json(Cache::remember($key, is_int($width) ? 3 : 15, fn () => [
            'symbol' => $company->symbol, 'interval' => $interval,
            'candles' => $this->candleRows($company, $width, $limit, $before, $tz, $realDay),
        ]));
    }

    private function candleRows(object $company, int|string $width, int $limit, ?string $before, string $tz, mixed $realDay): array
    {
        $bind = ['company' => $company->id, 'limit' => $limit];
        $where = '';
        if ($before !== null) {
            $where .= ' AND bucket < to_timestamp(:before::double precision / 1000)';
            $bind['before'] = $before;
        }
        if (is_int($width)) {
            $bucket = "date_bin(interval '$width minutes', bucket, TIMESTAMPTZ '2000-01-01 00:00:00+03')";
            if ($realDay) {
                $where .= ' AND bucket >= ((:real_day::date + 1)::timestamp AT TIME ZONE :tz)';
                $bind += ['real_day' => $realDay, 'tz' => $tz];
            }
        } else {
            // The Saudi trading week starts on Sunday.
            $bucket = $width === 'week'
                ? "(date_trunc('week', (bucket AT TIME ZONE :tz) + interval '1 day') - interval '1 day') AT TIME ZONE :tz2"
                : "date_trunc('$width', bucket AT TIME ZONE :tz) AT TIME ZONE :tz2";
            $bind += ['tz' => $tz, 'tz2' => $tz];
            // Only as far back as the bars asked for can reach, with room for
            // weekends and holidays, instead of the company's whole history.
            $days = (int) ceil($limit * ['day' => 2.0, 'week' => 7.5, 'month' => 32][$width]) + 15;
            $where .= $before !== null
                ? " AND bucket >= to_timestamp(:before2::double precision / 1000) - make_interval(days => $days)"
                : " AND bucket >= now() - make_interval(days => $days)";
            if ($before !== null) {
                $bind['before2'] = $before;
            }
        }
        if ($width === 'day' && $realDay) {
            // Days from the real exchange are stored as one bar each: read them
            // as they are, and group only the days traded on this site.
            unset($bind['tz'], $bind['tz2']);
            $rows = DB::select(<<<SQL
                WITH p AS (SELECT :ptz::text AS tz, ((:cut::date + 1)::timestamp AT TIME ZONE :ptz2::text) AS cut),
                base AS (
                    SELECT bucket AS at, open, high, low, close, volume, bucket >= p.cut AS live,
                           date_trunc('day', bucket AT TIME ZONE p.tz) AT TIME ZONE p.tz AS day
                    FROM candles, p
                    WHERE company_id = :company AND interval = '1m'$where)
                SELECT * FROM (
                    SELECT day AS bucket, open, high, low, close, volume FROM base WHERE NOT live
                    UNION ALL
                    SELECT day, (array_agg(open ORDER BY at))[1], max(high), min(low),
                           (array_agg(close ORDER BY at DESC))[1], sum(volume)
                    FROM base WHERE live GROUP BY day) days
                ORDER BY bucket DESC LIMIT :limit
                SQL, $bind + ['ptz' => $tz, 'ptz2' => $tz, 'cut' => $realDay]);
        } else {
            $rows = DB::select(<<<SQL
                SELECT $bucket AS bucket, (array_agg(open ORDER BY bucket))[1] AS open, max(high) AS high, min(low) AS low,
                       (array_agg(close ORDER BY bucket DESC))[1] AS close, sum(volume) AS volume
                FROM candles
                WHERE company_id = :company AND interval = '1m'$where
                GROUP BY 1 ORDER BY 1 DESC LIMIT :limit
                SQL, $bind);
        }

        return array_map(fn ($r) => [
            'bucket' => $r->bucket, 'open' => (int) $r->open, 'high' => (int) $r->high, 'low' => (int) $r->low,
            'close' => (int) $r->close, 'volume' => (int) $r->volume,
        ], array_reverse($rows));
    }

    /**
     * The whales list. Amounts of cash are never shown, and holdings appear
     * as company names and weights only.
     *
     * Without ?period: every member ranked by net worth (cash and shares at
     * the last price, less bank debt). With ?period=day|week|month|quarter|
     * year: the ten best and the ten worst by what they earned from trading
     * over that period, as a percentage; money and shares that came from
     * outside the market are left out. Bot accounts never appear.
     */
    public function leaderboard(Request $request): JsonResponse
    {
        $period = $request->query('period');
        $holdings = \App\Services\Networth::holdings();
        if ($period !== null && $period !== 'worth') {
            abort_unless(isset(\App\Services\Networth::PERIODS[$period]), 422, 'فترة غير معروفة');
            $all = \App\Services\Networth::gains($period);   // best first
            $row = fn (array $t, int $rank) => [
                'rank' => $rank, 'user_id' => $t['user_id'], 'alias' => $t['alias'], 'profit_bps' => $t['profit_bps'],
                'since' => $t['since'], 'top' => $holdings[$t['user_id']] ?? [],
            ];
            $winners = array_slice(array_values(array_filter($all, fn ($t) => $t['profit_bps'] > 0)), 0, 10);
            $losers = array_slice(array_reverse(array_values(array_filter($all, fn ($t) => $t['profit_bps'] < 0))), 0, 10);

            return response()->json([
                'period' => $period,
                'winners' => array_map($row, $winners, array_keys($winners) ? range(1, count($winners)) : []),
                'losers' => array_map($row, $losers, array_keys($losers) ? range(1, count($losers)) : []),
            ]);
        }
        $rank = 0;
        $traders = array_map(function ($r) use (&$rank, $holdings) {
            return [
                'rank' => ++$rank, 'user_id' => (int) $r->id, 'alias' => $r->alias,
                'net_worth' => (int) $r->net_worth, 'holdings' => (int) $r->holdings, 'top' => $holdings[$r->id] ?? [],
            ];
        }, \App\Services\Networth::now());

        return response()->json(['traders' => $traders]);
    }

    /**
     * Largest holders of one company. Bot accounts appear under their fund
     * name; the share is of all shares currently held.
     */
    public function holders(Request $request, string $symbol): JsonResponse
    {
        $company = $this->company($symbol);
        $limit = min(max((int) $request->query('limit', 10), 1), 100);
        $total = (int) $company->shares_outstanding;
        $founders = (int) $company->founder_shares;
        $rows = DB::select(<<<'SQL'
            SELECT CASE WHEN u.role = 'bot' THEN u.name ELSE u.alias END AS holder,
                   u.role = 'bot' AS is_fund, p.qty
            FROM positions p JOIN users u ON u.id = p.user_id
            WHERE p.company_id = ? AND p.qty > 0
            ORDER BY p.qty DESC, u.id
            LIMIT ?
            SQL, [$company->id, $limit]);

        $holders = array_map(fn ($r) => [
            'holder' => $r->holder, 'is_fund' => (bool) $r->is_fund, 'qty' => (int) $r->qty,
            'share_bps' => intdiv((int) $r->qty * 10000, $total),
        ], $rows);
        if ($founders > 0) {
            array_unshift($holders, ['holder' => 'المؤسسون (أسهم غير متداولة)', 'is_fund' => false,
                'qty' => $founders, 'share_bps' => intdiv($founders * 10000, $total)]);
        }

        return response()->json([
            'symbol' => $company->symbol,
            'issued_shares' => $total,
            'free_float' => $total - $founders,
            'total_held' => (int) DB::table('positions')->where('company_id', $company->id)->sum('qty'),
            'holders' => $holders,
        ]);
    }

    /** The company file: who it is, how many shares it has, and its announcements. */
    public function profile(string $symbol): JsonResponse
    {
        $c = $this->company($symbol);
        $range = DB::selectOne(
            "SELECT max(high) AS high, min(low) AS low FROM candles
             WHERE company_id = ? AND interval = '1m' AND bucket >= now() - interval '365 days'", [$c->id]);
        $news = DB::table('news')->where('company_id', $c->id)->orderByDesc('id')->limit(50)
            ->get(['id', 'title', 'body', 'impact_bps', 'created_at']);

        return response()->json([
            'symbol' => $c->symbol, 'name' => $c->name, 'status' => $c->status,
            'sector' => $c->sector_id ? DB::table('sectors')->where('id', $c->sector_id)->value('name') : null,
            'about' => $c->about, 'founded_year' => $c->founded_year, 'headquarters' => $c->headquarters, 'website' => $c->website,
            'listed_at' => $c->listed_at,
            'shares_outstanding' => (int) $c->shares_outstanding, 'founder_shares' => (int) $c->founder_shares,
            'free_float' => (int) $c->shares_outstanding - (int) $c->founder_shares,
            'par_value' => (int) $c->par_value, 'equity' => (int) $c->equity, 'net_income' => (int) $c->net_income,
            'holders' => DB::table('positions')->where('company_id', $c->id)->where('qty', '>', 0)->count(),
            'year_high' => $range->high === null ? null : (int) $range->high,
            'year_low' => $range->low === null ? null : (int) $range->low,
            'announcements' => $news->map(fn ($n) => [
                'id' => (int) $n->id, 'title' => $n->title, 'body' => $n->body,
                'kind' => $n->impact_bps > 0 ? 'positive' : ($n->impact_bps < 0 ? 'negative' : 'neutral'),
                'created_at' => $n->created_at,
            ]),
        ]);
    }

    /** Ranges the history can be asked for: how far back, and the width of one candle. */
    private const RANGES = [
        '1d' => ['1 day', '1 minute'], '2d' => ['2 days', '5 minutes'], '1w' => ['7 days', '15 minutes'],
        '1m' => ['1 month', '1 hour'], '3m' => ['3 months', 'day'], '6m' => ['6 months', 'day'],
        '1y' => ['1 year', 'day'], '2y' => ['2 years', 'day'], 'all' => [null, 'day'],
    ];

    /**
     * Price history for a range: candles for the chart, sized to the range,
     * and one row per trading day for the table. Days are days in the
     * market's time zone. History starts when the company began trading here.
     */
    public function history(Request $request, string $symbol): JsonResponse
    {
        $company = $this->company($symbol);
        $key = (string) $request->query('range', '1m');
        abort_unless(isset(self::RANGES[$key]), 422, 'المدة غير معروفة');
        [$back, $width] = self::RANGES[$key];
        $tz = (string) (Ledger::setting('market_timezone') ?: 'Asia/Riyadh');
        $since = $back === null ? "'-infinity'::timestamptz" : "now() - interval '$back'";
        $day = 'date_trunc(\'day\', bucket, ?)';
        $bucket = $width === 'day' ? $day : "date_bin(interval '$width', bucket, TIMESTAMPTZ '2000-01-01 00:00:00+00')";

        $aggregate = fn (string $expr, array $bind) => DB::select(<<<SQL
            SELECT b AS bucket, (array_agg(open ORDER BY bucket))[1] AS open, max(high) AS high, min(low) AS low,
                   (array_agg(close ORDER BY bucket DESC))[1] AS close, sum(volume) AS volume
            FROM (SELECT *, $expr AS b FROM candles
                  WHERE company_id = ? AND interval = '1m' AND bucket >= $since) x
            GROUP BY b ORDER BY b
            SQL, $bind);
        $shape = fn ($r) => [
            'bucket' => $r->bucket, 'open' => (int) $r->open, 'high' => (int) $r->high, 'low' => (int) $r->low,
            'close' => (int) $r->close, 'volume' => (int) $r->volume,
        ];

        $candles = array_map($shape, $aggregate($bucket, $width === 'day' ? [$tz, $company->id] : [$company->id]));
        $days = $width === 'day' ? $candles : array_map($shape, $aggregate($day, [$tz, $company->id]));
        // Change against the previous trading day in the range.
        foreach ($days as $i => &$d) {
            $prev = $i > 0 ? $days[$i - 1]['close'] : null;
            $d['change_bps'] = $prev ? (int) round(($d['close'] - $prev) * 10000 / $prev) : null;
        }
        unset($d);

        return response()->json([
            'symbol' => $company->symbol, 'range' => $key, 'candle' => $width,
            'candles' => $candles, 'days' => array_reverse($days),
            'first_day' => DB::table('candles')->where('company_id', $company->id)->where('interval', '1m')->min('bucket'),
        ]);
    }

    public function news(): JsonResponse
    {
        $rows = DB::table('news as n')->leftJoin('companies as c', 'c.id', '=', 'n.company_id')
            ->orderByDesc('n.id')->limit(30)
            ->get(['n.id', 'c.symbol', 'c.name', 'n.title', 'n.body', 'n.created_at']);

        return response()->json(['news' => $rows]);
    }

    private function company(string $symbol): object
    {
        $company = DB::table('companies')->where('symbol', $symbol)->first();
        abort_if($company === null, 404, 'الشركة غير موجودة');

        return $company;
    }
}
