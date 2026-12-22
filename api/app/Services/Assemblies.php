<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * General assemblies, modelled on the Saudi market.
 *
 * The board (the admin) recommends a cash dividend, bonus shares, or both and
 * calls the shareholders. Members who hold the share vote until the meeting;
 * a vote weighs what its holder owns when the votes are counted. Founders'
 * shares and the automated wallets do not attend, so attendance and the
 * majority are measured on members' shares only.
 *
 *  - Ordinary assembly (cash dividend): quorum a quarter of the shares at the
 *    first meeting; a second meeting an hour later is valid with whoever
 *    attends. Passes with more than half of the shares present.
 *  - Extraordinary assembly (capital increase by bonus shares): quorum half,
 *    then a quarter an hour later, then a third meeting the next day valid
 *    with whoever attends. Passes with three quarters of the shares present.
 *
 * Once approved, the holders at the end of the meeting's trading day are
 * entitled. Cash is paid on the distribution day. Bonus shares are added
 * before the next session: waiting orders are cancelled, every holding grows
 * by the ratio, the reference price and the price history are divided by it,
 * and the part of a share a holder is left with is paid in cash.
 *
 * run() is called every minute by the scheduler and moves each assembly on.
 */
class Assemblies
{
    /** Share of members' shares (basis points) that must attend each meeting; 0: whoever attends. */
    public const QUORUM = ['ordinary' => [2500, 0], 'extraordinary' => [5000, 2500, 0]];

    /** The board must pay within this many days of the entitlement. */
    public const PAY_WITHIN_DAYS = 15;

    public static function timezone(): string
    {
        return (string) (Ledger::setting('market_timezone') ?: 'Asia/Riyadh');
    }

    /** The market's calendar day. */
    public static function today(): string
    {
        return now(self::timezone())->toDateString();
    }

    /**
     * The board's recommendation. Returns the new assembly's id.
     *
     * @param  array{cash_per_share?: int, bonus_num?: int, bonus_den?: int, period?: string, meeting_at?: string, pay_on?: ?string, direct?: bool}  $d
     */
    public static function announce(object $company, array $d, ?int $adminId): int
    {
        $cash = (int) ($d['cash_per_share'] ?? 0);
        $num = (int) ($d['bonus_num'] ?? 0);
        $den = (int) ($d['bonus_den'] ?? 0);
        $direct = (bool) ($d['direct'] ?? false);
        $kind = $direct ? 'board' : ($num > 0 ? 'extraordinary' : 'ordinary');
        $meeting = $direct ? now() : Carbon::parse($d['meeting_at']);
        $day = $meeting->copy()->setTimezone(self::timezone())->toDateString();
        $pay = $cash > 0 ? ($d['pay_on'] ?? Carbon::parse($day)->addDays(7)->toDateString()) : null;

        return DB::transaction(function () use ($company, $cash, $num, $den, $kind, $direct, $meeting, $day, $pay, $d, $adminId) {
            $id = (int) DB::table('assemblies')->insertGetId([
                'company_id' => $company->id, 'kind' => $kind, 'cash_per_share' => $cash,
                'bonus_num' => $num, 'bonus_den' => $num > 0 ? $den : 0, 'period' => trim((string) ($d['period'] ?? '')),
                'meeting_at' => $meeting, 'pay_on' => $pay, 'created_by' => $adminId,
                'status' => $direct ? 'approved' : 'voting',
                'eligible_on' => $direct ? $day : null, 'decided_at' => $direct ? now() : null,
            ]);
            $a = DB::table('assemblies')->find($id);
            $what = self::describe($a);
            if ($direct) {
                self::news($company, "مجلس إدارة {$company->name} يقر توزيع أرباح مرحلية: $what",
                    "الأحقية لمالكي السهم بنهاية تداول يوم {$day}، والتوزيع يوم $pay.", $adminId);
            } else {
                $name = $kind === 'extraordinary' ? 'الجمعية العامة غير العادية' : 'الجمعية العامة العادية';
                self::news($company, "مجلس إدارة {$company->name} يوصي بـ$what ويدعو إلى $name",
                    'موعد الاجتماع '.self::when($meeting).'. التصويت مفتوح لمالكي السهم من صفحة الجمعيات العامة حتى موعد الاجتماع. '
                    .'الأحقية في حال الموافقة لمالكي السهم بنهاية تداول يوم انعقاد الجمعية.', $adminId);
            }

            return $id;
        });
    }

    /** "توزيع 1.50 ريال للسهم ومنح سهم لكل 4 أسهم". */
    public static function describe(object $a): string
    {
        $parts = [];
        if ($a->cash_per_share > 0) {
            $parts[] = 'توزيع '.number_format($a->cash_per_share / 100, 2).' ريال للسهم'.($a->period !== '' ? ' '.$a->period : '');
        }
        if ($a->bonus_num > 0) {
            $parts[] = 'زيادة رأس المال بمنح '.($a->bonus_num === 1 ? 'سهم' : $a->bonus_num.' أسهم').' لكل '
                .($a->bonus_den === 1 ? 'سهم' : $a->bonus_den.' أسهم');
        }

        return implode(' و', $parts);
    }

    private static function when(Carbon $at): string
    {
        return $at->copy()->setTimezone(self::timezone())->format('Y-m-d H:i');
    }

    private static function news(object $company, string $title, string $body = '', ?int $by = null): void
    {
        DB::table('news')->insert(['company_id' => $company->id, 'title' => mb_substr($title, 0, 200), 'body' => $body, 'created_by' => $by]);
    }

    /** Shares each member holds in a company. Automated wallets are left out. */
    private static function memberShares(int $companyId): array
    {
        return DB::table('positions as p')->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.company_id', $companyId)->where('p.qty', '>', 0)
            ->where('u.role', '<>', 'bot')->where('u.status', 'active')
            ->pluck('p.qty', 'p.user_id')->map(fn ($q) => (int) $q)->all();
    }

    /** A member's vote; it can be changed until the meeting. Returns a message when refused. */
    public static function vote(int $assemblyId, int $userId, string $choice): ?string
    {
        $a = DB::table('assemblies')->find($assemblyId);
        if ($a === null || $a->status !== 'voting' || now()->gte(Carbon::parse($a->meeting_at))) {
            return 'التصويت على هذه الجمعية مغلق';
        }
        if (! isset(self::memberShares((int) $a->company_id)[$userId])) {
            return 'التصويت لمالكي السهم فقط';
        }
        DB::table('assembly_votes')->upsert(
            [['assembly_id' => $assemblyId, 'user_id' => $userId, 'choice' => $choice, 'voted_at' => now()]],
            ['assembly_id', 'user_id'], ['choice', 'voted_at']);

        return null;
    }

    /** Attendance so far: members' shares, the shares that voted, and the quorum of this meeting. */
    public static function attendance(object $a): array
    {
        $held = self::memberShares((int) $a->company_id);
        $present = 0;
        foreach (DB::table('assembly_votes')->where('assembly_id', $a->id)->pluck('user_id') as $user) {
            $present += $held[$user] ?? 0;
        }

        return ['base' => array_sum($held), 'present' => $present,
            'quorum_bps' => self::QUORUM[$a->kind][$a->round - 1] ?? 0];
    }

    /** Moves every open assembly one step. Each is handled on its own so one failure does not hold the rest. */
    public static function run(): void
    {
        $open = DB::table('assemblies')->whereIn('status', ['voting', 'approved', 'entitled'])->orderBy('id')->pluck('id');
        foreach ($open as $id) {
            try {
                self::step((int) $id);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    public static function step(int $id): void
    {
        $a = DB::table('assemblies')->find($id);
        if ($a === null) {
            return;
        }
        $company = DB::table('companies')->find($a->company_id);
        if ($a->status === 'voting' && now()->gte(Carbon::parse($a->meeting_at))) {
            self::count($a, $company);
        } elseif ($a->status === 'approved' && self::today() > $a->eligible_on) {
            self::entitle($a, $company);
        } elseif ($a->status === 'entitled' && self::today() >= max($a->pay_on, Carbon::parse($a->eligible_on)->addDay()->toDateString())) {
            self::pay($a, $company);
        }
    }

    /** The meeting: checks the quorum, counts the votes, announces the result. */
    private static function count(object $a, object $company): void
    {
        DB::transaction(function () use ($a, $company) {
            $held = self::memberShares((int) $a->company_id);
            $base = array_sum($held);
            $tally = ['yes' => 0, 'no' => 0, 'abstain' => 0];
            foreach (DB::table('assembly_votes')->where('assembly_id', $a->id)->get() as $v) {
                $shares = $held[$v->user_id] ?? 0;
                $tally[$v->choice] += $shares;
                DB::table('assembly_votes')->where('assembly_id', $a->id)->where('user_id', $v->user_id)->update(['shares' => $shares]);
            }
            $present = array_sum($tally);
            $rounds = self::QUORUM[$a->kind];
            $need = $rounds[$a->round - 1];
            $counted = ['base_shares' => $base, 'yes_shares' => $tally['yes'], 'no_shares' => $tally['no'], 'abstain_shares' => $tally['abstain']];
            $share = $base > 0 ? number_format($present * 100 / $base, 2) : '0.00';

            if ($present === 0 || $present * 10000 < $base * $need) {
                if ($a->round < count($rounds)) {
                    $next = Carbon::parse($a->meeting_at)->add($a->round === 1 ? '1 hour' : '1 day');
                    DB::table('assemblies')->where('id', $a->id)->update($counted + ['round' => $a->round + 1, 'meeting_at' => $next]);
                    self::news($company, "عدم اكتمال النصاب في جمعية {$company->name}: الاجتماع ".($a->round === 1 ? 'الثاني' : 'الثالث').' '.self::when($next),
                        "حضر $share% من أسهم المساهمين والمطلوب ".($need / 100).'%. التصويت مستمر حتى موعد الاجتماع القادم.');
                } else {
                    DB::table('assemblies')->where('id', $a->id)->update($counted + ['status' => 'no_quorum', 'decided_at' => now()]);
                    self::news($company, "لم تنعقد جمعية {$company->name} لعدم حضور أي مساهم", 'سقطت التوصية: '.self::describe($a).'.');
                }

                return;
            }

            $pass = $a->kind === 'extraordinary' ? $tally['yes'] * 4 >= $present * 3 : $tally['yes'] * 2 > $present;
            $for = number_format($tally['yes'] * 100 / $present, 2);
            $day = self::today();
            DB::table('assemblies')->where('id', $a->id)->update($counted + [
                'status' => $pass ? 'approved' : 'rejected', 'decided_at' => now(), 'eligible_on' => $pass ? $day : null]);
            if ($pass) {
                self::news($company, "عمومية {$company->name} توافق على ".self::describe($a),
                    "نسبة الحضور $share% من أسهم المساهمين، والموافقة $for% من الأسهم الحاضرة. الأحقية لمالكي السهم بنهاية تداول يوم $day."
                    .($a->cash_per_share > 0 ? ' تاريخ التوزيع '.max($a->pay_on, Carbon::parse($day)->addDay()->toDateString()).'.' : '')
                    .($a->bonus_num > 0 ? ' تضاف أسهم المنحة ويعدَّل سعر السهم قبل جلسة التداول التالية.' : ''));
            } else {
                self::news($company, "عمومية {$company->name} ترفض ".self::describe($a),
                    "نسبة الحضور $share% من أسهم المساهمين، والموافقة $for% من الأسهم الحاضرة، والمطلوب "
                    .($a->kind === 'extraordinary' ? 'ثلاثة أرباع' : 'أكثر من نصف').' الأسهم الحاضرة.');
            }
        });
    }

    /**
     * The eligibility day has ended. Records who held what at its close, and
     * for a bonus issue halts the share, empties its book and adds the shares.
     */
    private static function entitle(object $a, object $company): void
    {
        if ($a->cash_per_share > 0 && $a->stage === '' && ! DB::table('assembly_entitlements')->where('assembly_id', $a->id)->exists()) {
            self::recordHolders($a);
        }
        if ($a->bonus_num > 0) {
            if ($a->stage === '') {
                // Stop trading in the share; the engine sees it within seconds.
                DB::transaction(function () use ($a, $company) {
                    DB::table('assemblies')->where('id', $a->id)->update(['stage' => 'halting', 'staged_at' => now(), 'resume_status' => $company->status]);
                    DB::table('companies')->where('id', $company->id)->where('status', 'trading')->update(['status' => 'halted']);
                });

                return;
            }
            if (Carbon::parse($a->staged_at)->gt(now()->subSeconds(30))) {
                return;
            }
            // Waiting orders are cancelled through the engine, which owns the book.
            $waiting = DB::table('orders')->where('company_id', $company->id)->whereIn('status', ['open', 'partial'])->get(['id', 'user_id']);
            if ($waiting->isNotEmpty()) {
                foreach ($waiting as $o) {
                    OrderQueue::send(['type' => 'cancel', 'user_id' => (int) $o->user_id, 'order_id' => (int) $o->id]);
                }

                return;
            }
            self::addBonusShares($a);
        }
        DB::table('assemblies')->where('id', $a->id)->update($a->cash_per_share > 0
            ? ['status' => 'entitled', 'stage' => '']
            : ['status' => 'done', 'stage' => '', 'done_at' => now()]);
    }

    /** Who held the share at the end of the eligibility day: today's holdings with every later trade undone. */
    private static function recordHolders(object $a): void
    {
        DB::transaction(function () use ($a) {
            $after = Carbon::parse($a->eligible_on, self::timezone())->addDay()->startOfDay()->toIso8601String();
            $rows = DB::select(<<<'SQL'
                SELECT p.user_id, p.qty - COALESCE(t.net, 0) AS qty
                FROM positions p
                LEFT JOIN (
                    SELECT user_id, sum(delta) AS net FROM (
                        SELECT buy_user_id AS user_id, qty AS delta FROM trades WHERE company_id = :c1 AND executed_at >= :t1
                        UNION ALL
                        SELECT sell_user_id, -qty FROM trades WHERE company_id = :c2 AND executed_at >= :t2) x
                    GROUP BY user_id) t ON t.user_id = p.user_id
                WHERE p.company_id = :c3 AND p.qty - COALESCE(t.net, 0) > 0
                SQL, ['c1' => $a->company_id, 'c2' => $a->company_id, 'c3' => $a->company_id, 't1' => $after, 't2' => $after]);
            $total = 0;
            foreach ($rows as $r) {
                $cash = (int) $r->qty * (int) $a->cash_per_share;
                $total += $cash;
                DB::table('assembly_entitlements')->insert(['assembly_id' => $a->id, 'user_id' => $r->user_id, 'qty' => $r->qty, 'cash' => $cash]);
            }
            DB::table('assemblies')->where('id', $a->id)->update(['cash_total' => $total]);
        });
    }

    /** The valid price at or below $p on the market's price grid. */
    public static function onGrid(int $p): int
    {
        $tick = match (true) {
            $p < 2500 => 1, $p < 5000 => 2, $p < 10000 => 5, $p < 25000 => 10, $p < 50000 => 20, default => 50,
        };

        return max($tick, intdiv($p, $tick) * $tick);
    }

    /**
     * Adds the bonus shares. The company is halted and has no waiting orders,
     * so nothing else touches its holdings while this runs.
     */
    private static function addBonusShares(object $a): void
    {
        DB::transaction(function () use ($a) {
            $n = (int) $a->bonus_num;
            $d = (int) $a->bonus_den;
            $company = DB::table('companies')->where('id', $a->company_id)->lockForUpdate()->first();
            $last = Shares::lastPrice((int) $company->id);
            $price = self::onGrid(intdiv($last * $d, $d + $n));
            $fund = Shares::fund();

            // Pledged shares grow with the holding they are part of.
            $pledged = [];
            foreach (DB::table('pledge_loans')->where('company_id', $company->id)->where('status', 'active')->lockForUpdate()->get() as $loan) {
                $more = intdiv((int) $loan->qty * $n, $d);
                DB::table('pledge_loans')->where('id', $loan->id)->update(['qty' => (int) $loan->qty + $more]);
                $pledged[$loan->user_id] = ($pledged[$loan->user_id] ?? 0) + $more;
            }

            $added = 0;
            $parts = 0;          // left-over parts of a share, in $d-ths
            $owed = [];          // cash for each holder's left-over part
            $holders = [];
            foreach (DB::table('positions')->where('company_id', $company->id)->where('qty', '>', 0)->lockForUpdate()->get() as $p) {
                $more = intdiv((int) $p->qty * $n, $d);
                $rest = ((int) $p->qty * $n) % $d;
                $lock = $pledged[$p->user_id] ?? 0;
                DB::table('positions')->where('user_id', $p->user_id)->where('company_id', $company->id)->update([
                    'qty' => (int) $p->qty + $more, 'pledged_qty' => (int) $p->pledged_qty + $lock, 'reserved_qty' => (int) $p->reserved_qty + $lock,
                ]);
                $added += $more;
                $parts += $rest;
                $cash = (int) $p->user_id === $fund ? 0 : intdiv($rest * $price, $d);
                if ($cash > 0) {
                    $owed[$p->user_id] = $cash;
                }
                $holders[] = (int) $p->user_id;
                DB::table('assembly_entitlements')->upsert(
                    [['assembly_id' => $a->id, 'user_id' => $p->user_id, 'qty' => $p->qty, 'bonus' => $more, 'fraction_cash' => $cash]],
                    ['assembly_id', 'user_id'], ['bonus', 'fraction_cash']);
            }

            // The left-over parts add up to whole shares. As on the market they are
            // sold together and each holder gets the price of his part: here the
            // liquidity fund takes them and pays, or the treasury when it cannot.
            $whole = $fund === null ? 0 : intdiv($parts, $d);
            if ($whole > 0) {
                DB::insert('INSERT INTO positions (user_id, company_id, qty, cost_total) VALUES (?, ?, ?, ?)
                    ON CONFLICT (user_id, company_id) DO UPDATE SET qty = positions.qty + EXCLUDED.qty, cost_total = positions.cost_total + EXCLUDED.cost_total',
                    [$fund, $company->id, $whole, $whole * $price]);
            }
            $due = array_sum($owed);
            if ($due > 0) {
                $treasury = (int) DB::table('ledger_accounts')->where('kind', 'sys_treasury')->value('id');
                $payer = $treasury;
                if ($fund !== null && $whole > 0) {
                    $fundCash = Ledger::account($fund, 'cash');
                    if ((int) DB::table('ledger_accounts')->where('id', $fundCash)->value('balance') >= $due) {
                        $payer = $fundCash;
                    }
                }
                foreach ($owed as $user => $cash) {
                    Ledger::move($payer, Ledger::account((int) $user, 'cash'), $cash, 'bonus_fraction', (int) $a->id);
                }
            }

            // The founders' shares grow by the same ratio; issued shares follow.
            $founders = intdiv((int) $company->founder_shares * $n, $d);
            $limit = (int) (Ledger::setting('daily_limit_bps') ?: 1000);
            DB::table('companies')->where('id', $company->id)->update([
                'shares_outstanding' => (int) $company->shares_outstanding + $added + $whole + $founders,
                'founder_shares' => (int) $company->founder_shares + $founders,
                'ref_price' => max(1, intdiv((int) $company->ref_price * $d, $d + $n)),
                'price_reset_id' => (int) (DB::table('trades')->where('company_id', $company->id)->max('id') ?? 0),
                'status' => $a->resume_status ?: 'trading',
            ]);

            // Prices before the issue are restated on the new share count, so the
            // chart and the indicators carry on without a step; volumes grow to match.
            $day = DB::table('daily_stats')->where('company_id', $company->id)->max('trade_date');
            $t = $d + $n;   // both are whole numbers checked when the assembly was called
            $down = fn (string $col) => "$col = GREATEST(1, $col * $d / $t)";
            foreach (['candles', 'maker_bars'] as $table) {
                DB::update("UPDATE $table SET {$down('open')}, {$down('high')}, {$down('low')}, {$down('close')}, volume = volume * $t / $d
                    WHERE company_id = ?", [$company->id]);
            }
            DB::update("UPDATE daily_stats SET {$down('prev_close')}, {$down('low_limit')}, {$down('high_limit')}, {$down('close')}, volume = volume * $t / $d
                WHERE company_id = ? AND trade_date < ?", [$company->id, $day]);
            DB::update('UPDATE daily_stats SET prev_close = ?, low_limit = ?, high_limit = ?, close = NULL WHERE company_id = ? AND trade_date = ?',
                [$price, intdiv($price * (10000 - $limit) + 9999, 10000), intdiv($price * (10000 + $limit), 10000), $company->id, $day]);
            DB::update("UPDATE bot_configs SET {$down('target_price')} WHERE company_id = ? AND target_price IS NOT NULL", [$company->id]);

            DB::table('assemblies')->where('id', $a->id)->update(['bonus_total' => $added + $whole + $founders, 'old_price' => $last, 'new_price' => $price]);
            self::news($company, "إضافة أسهم المنحة لمساهمي {$company->name} وتعديل سعر السهم",
                self::describe($a).'. السعر المرجعي بعد التعديل '.number_format($price / 100, 2).' ريال (كان '.number_format($last / 100, 2)
                .'). أُلغيت الأوامر القائمة على السهم، وكسور الأسهم صُرفت قيمتها نقدًا.');
            Live::account(...$holders);
        });
    }

    /** Distribution day: the cash reaches every entitled holder. */
    private static function pay(object $a, object $company): void
    {
        DB::transaction(function () use ($a, $company) {
            $treasury = (int) DB::table('ledger_accounts')->where('kind', 'sys_treasury')->value('id');
            $rows = DB::table('assembly_entitlements')->where('assembly_id', $a->id)->whereNull('paid_at')->where('cash', '>', 0)->lockForUpdate()->get();
            foreach ($rows as $r) {
                Ledger::move($treasury, Ledger::account((int) $r->user_id, 'cash'), (int) $r->cash, 'dividend', (int) $a->id);
            }
            DB::table('assembly_entitlements')->where('assembly_id', $a->id)->whereNull('paid_at')->update(['paid_at' => now()]);
            DB::table('assemblies')->where('id', $a->id)->update(['status' => 'done', 'done_at' => now()]);
            self::news($company, "إيداع أرباح {$company->name} في حسابات المساهمين",
                self::describe($a).'. إجمالي الموزَّع '.number_format($a->cash_total / 100, 2).' ريال على '.count($rows).' مساهم.');
        });
    }
}
