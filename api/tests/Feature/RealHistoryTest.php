<?php

namespace Tests\Feature;

use App\Services\Ledger;
use App\Services\RealHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RealHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_market_restarts_from_the_real_history(): void
    {
        $user = fn ($alias, $role) => DB::table('users')->insertGetId(['name' => $alias, 'alias' => $alias, 'mobile' => $alias, 'password' => 'x', 'role' => $role]);
        $fund = $user('mm-bot', 'bot');
        $user('noise-bot', 'bot');
        $member = $user('member-a', 'trader');
        $old = DB::table('companies')->insertGetId(['symbol' => '1120', 'name' => 'مصرف الراجحي', 'shares_outstanding' => 50000000, 'founder_shares' => 39000000, 'tick_size' => 5, 'ref_price' => 9500]);
        DB::table('positions')->insert([
            ['user_id' => $fund, 'company_id' => $old, 'qty' => 9000000, 'reserved_qty' => 500, 'pledged_qty' => 0, 'cost_total' => 1],
            ['user_id' => $member, 'company_id' => $old, 'qty' => 1000, 'reserved_qty' => 400, 'pledged_qty' => 300, 'cost_total' => 1],
        ]);
        // The member has a resting buy order holding 5,000.00 and a resting sale of 100 shares.
        $treasury = (int) DB::table('ledger_accounts')->where('kind', 'sys_treasury')->value('id');
        DB::transaction(function () use ($treasury, $member) {
            Ledger::move($treasury, Ledger::account($member, 'cash'), 1000000, 'test');
            Ledger::move(Ledger::account($member, 'cash'), Ledger::account($member, 'reserved'), 500000, 'test');
        });
        $order = fn ($side, $reserved) => DB::table('orders')->insertGetId(['user_id' => $member, 'company_id' => $old, 'side' => $side, 'kind' => 'limit',
            'price' => 9500, 'qty' => 100, 'status' => 'open', 'reserved_amount' => $reserved, 'idempotency_key' => $side]);
        $order('buy', 500000);
        $order('sell', 0);
        DB::insert("INSERT INTO candles (company_id, interval, bucket, open, high, low, close, volume) VALUES (?, '1m', now(), 9500, 9500, 9500, 9500, 5)", [$old]);

        $dir = sys_get_temp_dir().'/rh'.uniqid();
        mkdir($dir);
        $days = fn ($symbol, $from, $n, $start) => implode('', array_map(fn ($i) => sprintf("%s,%s,%d,%d,%d,%d,%d\n", $symbol,
            date('Y-m-d', strtotime("$from +$i day")), $start + $i * 10, $start + $i * 10 + 20, $start + $i * 10 - 5, $start + $i * 10 + 10, 1000 + $i), range(0, $n - 1)));
        file_put_contents("compress.zlib://$dir/bars.csv.gz", $days('1120', '2026-10-01', 40, 6000).$days('2010', '2026-12-08', 3, 4900).$days('9999', '2026-12-01', 5, 100));
        file_put_contents("$dir/list.json", json_encode([['symbol' => '1120', 'name' => 'الراجحي', 'close' => 6400], ['symbol' => '2010', 'name' => 'سابك', 'close' => 4930]]));

        $done = RealHistory::load("$dir/bars.csv.gz", "$dir/list.json");

        $this->assertEquals(['companies' => 2, 'added' => 1, 'bars' => 43, 'last_day' => '2026-12-10'], $done);
        $this->assertTrue(RealHistory::done());
        // The old company keeps its name and holders and moves to the real price.
        $this->assertEquals(['name' => 'مصرف الراجحي', 'ref_price' => 6400], (array) DB::table('companies')->where('id', $old)->first(['name', 'ref_price']));
        $new = DB::table('companies')->where('symbol', '2010')->first();
        $this->assertEquals([50000000, 39000000, 4930], [$new->shares_outstanding, $new->founder_shares, $new->ref_price]);
        $this->assertNull(DB::table('companies')->where('symbol', '9999')->first());
        // The free float of the new company is fully held by the two funds.
        $this->assertSame(11000000, (int) DB::table('positions')->where('company_id', $new->id)->sum('qty'));
        $this->assertSame(9000000, (int) DB::table('positions')->where('user_id', $fund)->where('company_id', $old)->value('qty'));
        // Orders are gone and what they held is back; the pledge stays.
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertEquals(['cash' => 1000000, 'reserved' => 0], Ledger::balances($member));
        $this->assertSame(300, (int) DB::table('positions')->where('user_id', $member)->value('reserved_qty'));
        $this->assertSame(0, (int) DB::table('positions')->where('user_id', $fund)->where('company_id', $old)->value('reserved_qty'));
        $this->assertSame(0, (int) DB::table('ledger_accounts')->sum('balance'));
        // One bar per real day, and the virtual bar is gone.
        $this->assertSame(40, DB::table('candles')->where('company_id', $old)->count());
        $this->assertSame(['2026-12-10', 4930], array_values((array) DB::selectOne("
            SELECT (bucket AT TIME ZONE 'Asia/Riyadh')::date::text AS d, close FROM candles WHERE company_id = ? ORDER BY bucket DESC LIMIT 1", [$new->id])));
        // The last month of sessions, each opening from the day before.
        $this->assertSame(30, DB::table('daily_stats')->where('company_id', $old)->count());
        $last = DB::table('daily_stats')->where('company_id', $old)->orderByDesc('trade_date')->first();
        $this->assertEquals(['2026-11-09', 6390, 6400], [$last->trade_date, $last->prev_close, $last->close]);
        $this->assertSame(2, DB::table('daily_stats')->where('company_id', $new->id)->count());

        // The index starts where the real one closed, and the list shows real prices.
        $market = $this->getJson('/api/v1/market')->assertOk()->json();
        $this->assertSame(1014593, $market['index']['value']);
        $this->assertSame(4930, collect($market['companies'])->firstWhere('symbol', '2010')['last']);
        $this->getJson('/api/v1/market/2010/history?range=all')->assertOk()->assertJsonCount(3, 'days');

        $this->artisan('market:real-history', ['--pending' => true])->assertFailed();
        $this->artisan('market:real-history')->assertSuccessful();   // already done: touches nothing
        $this->assertSame(43, DB::table('candles')->count());
    }
}
