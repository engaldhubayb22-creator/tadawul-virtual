<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrdersPruneTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_bots_dead_old_orders_are_deleted(): void
    {
        $company = DB::table('companies')->insertGetId(['symbol' => '9001', 'name' => 'شركة', 'shares_outstanding' => 1000000, 'tick_size' => 1, 'ref_price' => 1000]);
        $user = fn ($alias, $role) => DB::table('users')->insertGetId(['name' => $alias, 'alias' => $alias, 'mobile' => '05'.random_int(10000000, 99999999), 'password' => 'x', 'role' => $role]);
        $bot = $user('bot-a', 'bot');
        $member = $user('member-a', 'trader');
        $n = 0;
        $order = function ($owner, $status, $filled, $age) use ($company, &$n) {
            return DB::table('orders')->insertGetId([
                'user_id' => $owner, 'company_id' => $company, 'side' => 'buy', 'kind' => 'limit', 'price' => 1000, 'qty' => 10,
                'filled_qty' => $filled, 'status' => $status, 'idempotency_key' => 'k'.(++$n),
                'updated_at' => DB::raw("now() - interval '$age'"),
            ]);
        };
        $dead = [$order($bot, 'cancelled', 0, '3 hours'), $order($bot, 'expired', 0, '1 day'), $order($bot, 'cancelled', 0, '5 hours')];
        $kept = [
            $order($bot, 'cancelled', 0, '10 minutes'),   // too recent
            $order($bot, 'cancelled', 4, '3 hours'),      // traded in part
            $order($bot, 'filled', 10, '3 hours'),
            $order($bot, 'open', 0, '3 hours'),
            $order($member, 'cancelled', 0, '3 hours'),   // a member's history stays
        ];

        // Small slices, so the walk needs several steps and wraps round.
        $this->artisan('orders:prune', ['--batch' => 2])->assertSuccessful();

        $this->assertSame(0, DB::table('orders')->whereIn('id', $dead)->count());
        $this->assertSame(count($kept), DB::table('orders')->whereIn('id', $kept)->count());
        $this->assertSame(0, (int) json_decode(DB::table('settings')->where('key', 'orders_prune_cursor')->value('value')));
    }
}
