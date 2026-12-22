<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * What each member is worth, and how much of that they earned by trading.
 *
 * Net worth is cash plus shares at the last price, less what is owed to the
 * bank, so borrowing never counts as profit. Money or shares that come from
 * outside the market (an admin top-up, shares granted or taken away) are
 * recorded as "flows" and taken out of the result:
 *
 *     earned = net worth - everything put in
 *
 * A snapshot of both is kept for every day, and the gain over a period is the
 * change in "earned" since the snapshot at its start.
 */
class Networth
{
    /** Period name => days back to the snapshot it is measured from. */
    public const PERIODS = ['day' => 1, 'week' => 7, 'month' => 30, 'quarter' => 91, 'year' => 365];

    /** Every active member now: cash, stocks, net worth, holdings and total flows. @return list<object> */
    public static function now(): array
    {
        return DB::select(<<<'SQL'
            WITH px AS (
                SELECT c.id, COALESCE(
                    (SELECT price FROM trades WHERE company_id = c.id AND id > c.price_reset_id ORDER BY id DESC LIMIT 1),
                    (SELECT COALESCE(close, prev_close) FROM daily_stats WHERE company_id = c.id ORDER BY trade_date DESC LIMIT 1),
                    c.ref_price) AS last
                FROM companies c
            ), cash AS (
                SELECT user_id, sum(balance) AS amount FROM ledger_accounts
                WHERE user_id IS NOT NULL AND kind IN ('cash', 'reserved') GROUP BY user_id
            ), stock AS (
                SELECT p.user_id, sum(p.qty * px.last) AS amount, count(*) FILTER (WHERE p.qty > 0) AS holdings
                FROM positions p JOIN px ON px.id = p.company_id GROUP BY p.user_id
            ), debt AS (
                SELECT user_id, sum(amount) AS amount FROM (
                    SELECT user_id, principal + fee AS amount FROM financings WHERE status IN ('active', 'liquidating')
                    UNION ALL
                    SELECT user_id, principal + fee FROM pledge_loans WHERE status = 'active') owed
                GROUP BY user_id
            ), put_in AS (
                SELECT user_id, sum(amount) AS amount, count(*) AS entries FROM member_flows GROUP BY user_id
            )
            SELECT u.id, u.alias,
                   COALESCE(cash.amount, 0) AS cash, COALESCE(stock.amount, 0) AS stocks,
                   COALESCE(cash.amount, 0) + COALESCE(stock.amount, 0) - COALESCE(debt.amount, 0) AS net_worth,
                   COALESCE(stock.holdings, 0) AS holdings,
                   COALESCE(put_in.amount, 0) AS flows, COALESCE(put_in.entries, 0) AS flow_entries
            FROM users u
            LEFT JOIN cash ON cash.user_id = u.id
            LEFT JOIN stock ON stock.user_id = u.id
            LEFT JOIN debt ON debt.user_id = u.id
            LEFT JOIN put_in ON put_in.user_id = u.id
            WHERE u.role <> 'bot' AND u.status = 'active'
            ORDER BY net_worth DESC, u.id
            SQL);
    }

    /**
     * What each member holds, as names and weights only: the share of their
     * stock portfolio in each company, largest first. No quantities or values.
     * @return array<int, list<array{symbol: string, name: string, bps: int}>>
     */
    public static function holdings(int $top = 5): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT p.user_id, c.symbol, c.name, p.qty * COALESCE(
                    (SELECT price FROM trades WHERE company_id = c.id AND id > c.price_reset_id ORDER BY id DESC LIMIT 1),
                    (SELECT COALESCE(close, prev_close) FROM daily_stats WHERE company_id = c.id ORDER BY trade_date DESC LIMIT 1),
                    c.ref_price) AS value
            FROM positions p
            JOIN users u ON u.id = p.user_id AND u.role <> 'bot' AND u.status = 'active'
            JOIN companies c ON c.id = p.company_id
            WHERE p.qty > 0
            ORDER BY p.user_id, value DESC
            SQL);
        $total = [];
        foreach ($rows as $r) {
            $total[$r->user_id] = ($total[$r->user_id] ?? 0) + (int) $r->value;
        }
        $out = [];
        foreach ($rows as $r) {
            if (count($out[$r->user_id] ?? []) < $top && $total[$r->user_id] > 0) {
                $out[$r->user_id][] = ['symbol' => $r->symbol, 'name' => $r->name, 'bps' => (int) round((int) $r->value * 10000 / $total[$r->user_id])];
            }
        }

        return $out;
    }

    /** Money or shares (at their value) that entered (+) or left (-) a member's account from outside the market. */
    public static function flow(int $userId, int $amount, string $kind): void
    {
        if ($amount === 0) {
            return;
        }
        // A member with nothing on record yet: what they had before this
        // move is their starting point. The move itself is already in their
        // net worth, so take it back out.
        if (! DB::table('member_flows')->where('user_id', $userId)->exists()) {
            foreach (self::now() as $m) {
                if ((int) $m->id === $userId) {
                    DB::table('member_flows')->insert(['user_id' => $userId, 'amount' => (int) $m->net_worth - $amount, 'kind' => 'opening']);
                }
            }
        }
        DB::table('member_flows')->insert(['user_id' => $userId, 'amount' => $amount, 'kind' => $kind]);
    }

    /** The value of shares moved by the admin, at the last price. */
    public static function shareFlow(int $userId, int $companyId, int $qty, string $kind): void
    {
        $price = (int) DB::selectOne('
            SELECT COALESCE(
                (SELECT price FROM trades WHERE company_id = c.id AND id > c.price_reset_id ORDER BY id DESC LIMIT 1),
                (SELECT COALESCE(close, prev_close) FROM daily_stats WHERE company_id = c.id ORDER BY trade_date DESC LIMIT 1),
                c.ref_price) AS last FROM companies c WHERE c.id = ?', [$companyId])->last;
        self::flow($userId, $qty * $price, $kind);
    }

    /**
     * A member seen for the first time starts from zero: what they hold at
     * that moment (their starting grant) counts as put in, not as earned.
     */
    public static function open(): void
    {
        $rows = [];
        foreach (self::now() as $m) {
            if ((int) $m->flow_entries === 0) {
                $rows[] = ['user_id' => $m->id, 'amount' => (int) $m->net_worth, 'kind' => 'opening'];
            }
        }
        if ($rows) {
            DB::table('member_flows')->insert($rows);
        }
    }

    /** Record today's standing of every member; run through the day, the last run is the day's close. */
    public static function snapshot(): int
    {
        self::open();
        $tz = (string) (Ledger::setting('market_timezone') ?: 'Asia/Riyadh');
        $members = self::now();
        foreach ($members as $m) {
            DB::statement('
                INSERT INTO networth_days (user_id, day, net_worth, flows) VALUES (?, (now() AT TIME ZONE ?)::date, ?, ?)
                ON CONFLICT (user_id, day) DO UPDATE SET net_worth = EXCLUDED.net_worth, flows = EXCLUDED.flows',
                [$m->id, $tz, (int) $m->net_worth, (int) $m->flows]);
        }

        return count($members);
    }

    /**
     * Gains over a period, best first. Each row: profit (halalas), profit_bps
     * of the capital it was made on, and the day it is measured from.
     * @return list<array<string, mixed>>
     */
    public static function gains(string $period): array
    {
        self::open();
        $tz = (string) (Ledger::setting('market_timezone') ?: 'Asia/Riyadh');
        // The snapshot each member is measured from: the last one on or before
        // the start of the period, else their first.
        $from = DB::select('
            SELECT DISTINCT ON (user_id) user_id, day, net_worth, flows FROM (
                SELECT *, day <= (now() AT TIME ZONE ?)::date - ?::int AS before FROM networth_days
                WHERE day < (now() AT TIME ZONE ?)::date) s
            ORDER BY user_id, before DESC, CASE WHEN before THEN day END DESC, day ASC',
            [$tz, self::PERIODS[$period], $tz]);
        $base = [];
        foreach ($from as $f) {
            $base[$f->user_id] = $f;
        }

        $out = [];
        foreach (self::now() as $m) {
            $b = $base[$m->id] ?? null;
            // No snapshot yet: measured from the moment they were first seen.
            $startWorth = $b ? (int) $b->net_worth : 0;
            $startFlows = $b ? (int) $b->flows : 0;
            $added = (int) $m->flows - $startFlows;
            $profit = ((int) $m->net_worth - (int) $m->flows) - ($startWorth - $startFlows);
            $capital = $startWorth + max(0, $added);
            $out[] = [
                'user_id' => (int) $m->id, 'alias' => $m->alias, 'net_worth' => (int) $m->net_worth,
                'profit' => $profit, 'profit_bps' => $capital > 0 ? (int) round($profit * 10000 / $capital) : 0,
                'since' => $b?->day,
            ];
        }
        usort($out, fn ($a, $b) => [$b['profit_bps'], $b['profit']] <=> [$a['profit_bps'], $a['profit']]);

        return $out;
    }
}
