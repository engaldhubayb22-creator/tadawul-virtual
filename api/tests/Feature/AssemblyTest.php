<?php

namespace Tests\Feature;

use App\Services\Assemblies;
use App\Services\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class AssemblyTest extends TestCase
{
    use RefreshDatabase;

    private int $company;

    private int $fund;

    private array $members = [];

    protected function setUp(): void
    {
        parent::setUp();
        Redis::connection('engine')->del('orders:in');
        $user = fn ($alias, $role) => DB::table('users')->insertGetId(['name' => $alias, 'alias' => $alias, 'mobile' => $alias, 'password' => 'x', 'role' => $role]);
        $this->fund = $user('mm-bot', 'bot');
        foreach (['a' => 600, 'b' => 300, 'c' => 101] as $alias => $qty) {
            $this->members[$alias] = $user($alias, 'trader');
        }
        // 1,000,000 issued: 600,000 founders, the fund holds most of the rest.
        $this->company = DB::table('companies')->insertGetId(['symbol' => '2010', 'name' => 'سابك', 'shares_outstanding' => 1000000,
            'founder_shares' => 600000, 'ref_price' => 10000]);
        DB::table('positions')->insert([
            ['user_id' => $this->fund, 'company_id' => $this->company, 'qty' => 398999, 'reserved_qty' => 0, 'pledged_qty' => 0, 'cost_total' => 1],
            ['user_id' => $this->members['a'], 'company_id' => $this->company, 'qty' => 600, 'reserved_qty' => 0, 'pledged_qty' => 0, 'cost_total' => 6000000],
            ['user_id' => $this->members['b'], 'company_id' => $this->company, 'qty' => 300, 'reserved_qty' => 0, 'pledged_qty' => 0, 'cost_total' => 3000000],
            ['user_id' => $this->members['c'], 'company_id' => $this->company, 'qty' => 101, 'reserved_qty' => 0, 'pledged_qty' => 0, 'cost_total' => 1010000],
        ]);
        DB::table('daily_stats')->insert(['company_id' => $this->company, 'trade_date' => Assemblies::today(), 'prev_close' => 10000,
            'low_limit' => 9000, 'high_limit' => 11000, 'volume' => 50]);
    }

    private function convene(array $d): int
    {
        return Assemblies::announce(DB::table('companies')->find($this->company), $d, null);
    }

    private function assembly(int $id): object
    {
        return DB::table('assemblies')->find($id);
    }

    private function cash(int $user): int
    {
        return (int) DB::table('ledger_accounts')->where('user_id', $user)->where('kind', 'cash')->value('balance');
    }

    public function test_a_cash_dividend_goes_through_the_vote_the_entitlement_day_and_the_payment(): void
    {
        $id = $this->convene(['cash_per_share' => 150, 'period' => 'عن النصف الثاني', 'meeting_at' => now()->addHour()->toIso8601String(),
            'pay_on' => Carbon::parse(Assemblies::today())->addDays(3)->toDateString()]);
        $this->assertSame('ordinary', $this->assembly($id)->kind);

        // Only holders vote; a vote can be changed until the meeting.
        $outsider = DB::table('users')->insertGetId(['name' => 'z', 'alias' => 'z', 'mobile' => 'z', 'password' => 'x', 'role' => 'trader']);
        $this->assertNotNull(Assemblies::vote($id, $outsider, 'yes'));
        $this->assertNotNull(Assemblies::vote($id, $this->fund, 'yes'));
        $this->assertNull(Assemblies::vote($id, $this->members['a'], 'no'));
        $this->assertNull(Assemblies::vote($id, $this->members['a'], 'yes'));
        $this->assertNull(Assemblies::vote($id, $this->members['c'], 'no'));

        // Before the meeting nothing is counted.
        Assemblies::run();
        $this->assertSame('voting', $this->assembly($id)->status);

        // The meeting: 701 of the members' 1,001 shares attend, 600 in favour.
        $this->travel(61)->minutes();
        Assemblies::run();
        $a = $this->assembly($id);
        $this->assertSame(['approved', 1001, 600, 101, Assemblies::today()], [$a->status, $a->base_shares, $a->yes_shares, $a->no_shares, $a->eligible_on]);
        $this->assertNotNull(Assemblies::vote($id, $this->members['b'], 'yes'));

        // Same day: nobody is entitled yet. Next day: holders at the close are
        // recorded, and a purchase made after the close does not count.
        Assemblies::run();
        $this->assertSame(0, DB::table('assembly_entitlements')->count());
        $this->travelTo(Carbon::parse(Assemblies::today(), 'Asia/Riyadh')->addDay()->setTime(0, 5));
        $order = fn ($user, $side) => DB::table('orders')->insertGetId(['user_id' => $user, 'company_id' => $this->company, 'side' => $side, 'kind' => 'limit',
            'price' => 10000, 'qty' => 50, 'filled_qty' => 50, 'status' => 'filled', 'idempotency_key' => "$side-$user"]);
        DB::table('trades')->insert(['company_id' => $this->company, 'buy_order_id' => $order($this->members['b'], 'buy'), 'sell_order_id' => $order($this->members['a'], 'sell'),
            'buy_user_id' => $this->members['b'], 'sell_user_id' => $this->members['a'], 'price' => 10000, 'qty' => 50, 'taker_side' => 'buy', 'executed_at' => now()]);
        DB::update('UPDATE positions SET qty = qty - 50 WHERE user_id = ? AND company_id = ?', [$this->members['a'], $this->company]);
        DB::update('UPDATE positions SET qty = qty + 50 WHERE user_id = ? AND company_id = ?', [$this->members['b'], $this->company]);
        Assemblies::run();
        $this->assertSame('entitled', $this->assembly($id)->status);
        $due = DB::table('assembly_entitlements')->where('assembly_id', $id)->pluck('cash', 'user_id');
        $this->assertSame([90000, 45000, 15150], [$due[$this->members['a']], $due[$this->members['b']], $due[$this->members['c']]]);
        $this->assertSame(0, $this->cash($this->members['a']));

        // Distribution day.
        $this->travel(3)->days();
        Assemblies::run();
        $this->assertSame('done', $this->assembly($id)->status);
        $this->assertSame([90000, 45000, 15150], [$this->cash($this->members['a']), $this->cash($this->members['b']), $this->cash($this->members['c'])]);
        $this->assertSame(398999 * 150, $this->cash($this->fund));
        $this->assertSame(0, (int) DB::table('ledger_accounts')->sum('balance'));
        Assemblies::run();
        $this->assertSame(90000, $this->cash($this->members['a']));   // paid once
    }

    public function test_quorum_rounds_and_rejection(): void
    {
        // Ordinary: 101 of 1,001 shares is under a quarter, so a second meeting an hour later counts whoever attends.
        $id = $this->convene(['cash_per_share' => 100, 'meeting_at' => now()->addMinutes(30)->toIso8601String()]);
        Assemblies::vote($id, $this->members['c'], 'no');
        $this->travel(31)->minutes();
        Assemblies::run();
        $a = $this->assembly($id);
        $this->assertSame(['voting', 2], [$a->status, $a->round]);
        $this->travel(61)->minutes();
        Assemblies::run();
        $this->assertSame('rejected', $this->assembly($id)->status);

        // Extraordinary: half, then a quarter, then whoever attends; nobody at all means no assembly.
        $id = $this->convene(['bonus_num' => 1, 'bonus_den' => 4, 'meeting_at' => now()->addMinutes(30)->toIso8601String()]);
        $this->assertSame('extraordinary', $this->assembly($id)->kind);
        $this->travel(31)->minutes();
        Assemblies::run();
        $this->travel(61)->minutes();
        Assemblies::run();
        $this->assertSame(3, $this->assembly($id)->round);
        $this->travel(25)->hours();
        Assemblies::run();
        $this->assertSame('no_quorum', $this->assembly($id)->status);

        // Three quarters are needed: 600 of 901 present is not enough.
        $id = $this->convene(['bonus_num' => 1, 'bonus_den' => 4, 'meeting_at' => now()->addMinutes(30)->toIso8601String()]);
        Assemblies::vote($id, $this->members['a'], 'yes');
        Assemblies::vote($id, $this->members['b'], 'abstain');
        $this->travel(31)->minutes();
        Assemblies::run();
        $this->assertSame('rejected', $this->assembly($id)->status);
    }

    public function test_bonus_shares_are_added_and_prices_restated(): void
    {
        $day = Assemblies::today();
        $loan = DB::table('pledge_loans')->insertGetId(['user_id' => $this->members['a'], 'company_id' => $this->company, 'qty' => 200,
            'principal' => 100000, 'fee' => 0, 'due_at' => now()->addDays(30)]);
        DB::update('UPDATE positions SET pledged_qty = 200, reserved_qty = 200 WHERE user_id = ?', [$this->members['a']]);
        DB::insert("INSERT INTO candles (company_id, interval, bucket, open, high, low, close, volume) VALUES (?, '1m', now() - interval '3 days', 9900, 10100, 9800, 10000, 400)", [$this->company]);
        DB::table('daily_stats')->insert(['company_id' => $this->company, 'trade_date' => Carbon::parse($day)->subDay()->toDateString(), 'prev_close' => 9900,
            'low_limit' => 8910, 'high_limit' => 10890, 'close' => 10000, 'volume' => 400]);
        // A resting sale by member b: 100 of his shares are held for it.
        $resting = DB::table('orders')->insertGetId(['user_id' => $this->members['b'], 'company_id' => $this->company, 'side' => 'sell', 'kind' => 'limit',
            'price' => 10500, 'qty' => 100, 'status' => 'open', 'time_in_force' => 'gtc', 'idempotency_key' => 'rest']);
        DB::update('UPDATE positions SET reserved_qty = 100 WHERE user_id = ?', [$this->members['b']]);
        $treasury = (int) DB::table('ledger_accounts')->where('kind', 'sys_treasury')->value('id');
        DB::transaction(fn () => Ledger::move($treasury, Ledger::account($this->fund, 'cash'), 1000000, 'test'));

        // One share for every four, with a cash dividend on the same agenda.
        $id = $this->convene(['cash_per_share' => 100, 'bonus_num' => 1, 'bonus_den' => 4, 'meeting_at' => now()->addMinutes(30)->toIso8601String()]);
        foreach ($this->members as $user) {
            Assemblies::vote($id, $user, 'yes');
        }
        $this->travel(31)->minutes();
        Assemblies::run();
        $this->assertSame('approved', $this->assembly($id)->status);

        // After the day ends the share is halted and its waiting orders are sent for cancelling.
        $this->travelTo(Carbon::parse($day, 'Asia/Riyadh')->addDay()->setTime(0, 2));
        DB::table('daily_stats')->insert(['company_id' => $this->company, 'trade_date' => Assemblies::today(), 'prev_close' => 10000,
            'low_limit' => 9000, 'high_limit' => 11000]);
        Assemblies::run();
        $this->assertSame('halted', DB::table('companies')->where('id', $this->company)->value('status'));
        $this->assertSame(60000, (int) DB::table('assembly_entitlements')->where('user_id', $this->members['a'])->value('cash'));
        $this->travel(1)->minutes();
        Assemblies::run();
        $queued = array_map(fn ($f) => json_decode($f['data'], true), array_values(Redis::connection('engine')->xrange('orders:in', '-', '+')));
        $this->assertSame([['type' => 'cancel', 'user_id' => $this->members['b'], 'order_id' => $resting]], $queued);
        $this->assertSame(600, (int) DB::table('positions')->where('user_id', $this->members['a'])->value('qty'));

        // The engine cancels it; the next pass adds the shares.
        DB::table('orders')->where('id', $resting)->update(['status' => 'cancelled']);
        DB::update('UPDATE positions SET reserved_qty = 0 WHERE user_id = ?', [$this->members['b']]);
        $this->travel(1)->minutes();
        Assemblies::run();

        $pos = fn ($user) => (array) DB::table('positions')->where('user_id', $user)->where('company_id', $this->company)->first(['qty', 'reserved_qty', 'pledged_qty', 'cost_total']);
        $this->assertSame(['qty' => 750, 'reserved_qty' => 250, 'pledged_qty' => 250, 'cost_total' => 6000000], $pos($this->members['a']));
        $this->assertSame(375, $pos($this->members['b'])['qty']);
        $this->assertSame(126, $pos($this->members['c'])['qty']);                // 101 * 1/4 = 25 and a quarter
        $this->assertSame(250, (int) DB::table('pledge_loans')->where('id', $loan)->value('qty'));
        // The quarter share of member c is paid at the new price of 80.00: 20.00. The fund's own 3/4 joins it to make one share.
        $this->assertSame(2000, $this->cash($this->members['c']));
        $this->assertSame(398999 + 99749 + 1, $pos($this->fund)['qty']);
        $this->assertSame(1000000 - 2000, $this->cash($this->fund));

        $c = DB::table('companies')->find($this->company);
        $this->assertSame(['trading', 750000, 8000], [$c->status, $c->founder_shares, $c->ref_price]);
        $this->assertSame((int) $c->shares_outstanding - (int) $c->founder_shares, (int) DB::table('positions')->where('company_id', $this->company)->sum('qty'));
        $this->assertSame(1250000, (int) $c->shares_outstanding);

        $today = DB::table('daily_stats')->where('company_id', $this->company)->where('trade_date', Assemblies::today())->first();
        $this->assertSame([8000, 7200, 8800], [$today->prev_close, $today->low_limit, $today->high_limit]);
        $old = DB::table('daily_stats')->where('company_id', $this->company)->orderBy('trade_date')->first();
        $this->assertSame([7920, 8000, 500], [$old->prev_close, $old->close, $old->volume]);
        $bar = DB::table('candles')->where('company_id', $this->company)->first();
        $this->assertSame([7920, 8080, 7840, 8000, 500], [$bar->open, $bar->high, $bar->low, $bar->close, $bar->volume]);

        $a = $this->assembly($id);
        $this->assertSame(['entitled', 10000, 8000], [$a->status, $a->old_price, $a->new_price]);
        $this->assertSame(0, (int) DB::table('ledger_accounts')->sum('balance'));
    }

    public function test_the_admin_calls_an_assembly_and_members_see_and_vote(): void
    {
        $admin = DB::table('users')->insertGetId(['name' => 'adm', 'alias' => 'adm', 'mobile' => 'adm', 'password' => 'x', 'role' => 'admin']);
        $token = fn ($id) => \App\Models\User::find($id)->createToken('t')->plainTextToken;
        $as = function ($id) use ($token) {
            $this->app['auth']->forgetGuards();

            return $this->withToken($token($id));
        };
        $meeting = now()->addDay()->toIso8601String();

        $as($this->members['a'])->postJson('/api/v1/admin/assemblies', ['symbol' => '2010', 'cash_per_share' => 100, 'meeting_at' => $meeting])->assertStatus(403);
        $as($admin)->postJson('/api/v1/admin/assemblies', ['symbol' => '2010', 'meeting_at' => $meeting])->assertStatus(422);
        $as($admin)->postJson('/api/v1/admin/assemblies', ['symbol' => '2010', 'bonus_num' => 1, 'bonus_den' => 2, 'direct' => true])->assertStatus(422);
        $as($admin)->postJson('/api/v1/admin/assemblies', ['symbol' => '2010', 'cash_per_share' => 100, 'meeting_at' => $meeting,
            'pay_on' => now()->addDays(40)->toDateString()])->assertStatus(422);
        $id = $as($admin)->postJson('/api/v1/admin/assemblies', ['symbol' => '2010', 'cash_per_share' => 100, 'meeting_at' => $meeting])
            ->assertCreated()->json('id');
        $as($admin)->postJson('/api/v1/admin/assemblies', ['symbol' => '2010', 'cash_per_share' => 50, 'meeting_at' => $meeting])->assertStatus(422);
        $this->assertSame(1, DB::table('news')->count());

        $as($this->members['a'])->postJson("/api/v1/assemblies/$id/vote", ['choice' => 'maybe'])->assertStatus(422);
        $as($this->members['a'])->postJson("/api/v1/assemblies/$id/vote", ['choice' => 'yes'])->assertOk();
        // The list shows attendance but not the votes while voting is open.
        $as($this->members['a'])->getJson('/api/v1/assemblies')->assertOk()
            ->assertJsonPath('assemblies.0.my_vote', 'yes')->assertJsonPath('assemblies.0.my_shares', 600)
            ->assertJsonPath('assemblies.0.present', 600)->assertJsonPath('assemblies.0.base', 1001)
            ->assertJsonPath('assemblies.0.yes', null)->assertJsonPath('assemblies.0.quorum_bps', 2500);
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->getJson('/api/v1/assemblies')->assertOk()->assertJsonPath('assemblies.0.my_vote', null);

        $as($admin)->postJson("/api/v1/admin/assemblies/$id/cancel")->assertOk();
        $as($admin)->postJson("/api/v1/admin/assemblies/$id/cancel")->assertStatus(409);

        // An interim dividend by the board needs no vote.
        $id = $as($admin)->postJson('/api/v1/admin/assemblies', ['symbol' => '2010', 'cash_per_share' => 25, 'direct' => true])->assertCreated()->json('id');
        $a = $this->assembly($id);
        $this->assertSame(['board', 'approved', Assemblies::today()], [$a->kind, $a->status, $a->eligible_on]);
    }
}
