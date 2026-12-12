<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Ledger;
use App\Services\OrderQueue;
use App\Services\Shares;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Members for a load test. "up" makes sure N test members exist, each with
 * the usual starting balance, and prints one access token per line. "down"
 * cancels their orders, hands their shares back to the liquidity fund and
 * suspends them, so they vanish from every list.
 */
class LoadTest extends Command
{
    protected $signature = 'loadtest {action : up or down} {count=100}';

    protected $description = 'Create or retire the test members used by the load test';

    private const PREFIX = 'lt_';

    public function handle(): int
    {
        return $this->argument('action') === 'up' ? $this->up((int) $this->argument('count')) : $this->down();
    }

    private function up(int $count): int
    {
        $password = bcrypt(bin2hex(random_bytes(16)));   // nobody signs in as these
        for ($i = 1; $i <= min($count, 2000); $i++) {
            $alias = self::PREFIX.str_pad((string) $i, 4, '0', STR_PAD_LEFT);
            $user = User::where('alias', $alias)->first();
            if (! $user) {
                $user = DB::transaction(function () use ($alias, $i, $password) {
                    $id = DB::table('users')->insertGetId(['name' => 'اختبار ضغط', 'alias' => $alias,
                        'mobile' => '059'.str_pad((string) $i, 7, '0', STR_PAD_LEFT), 'password' => $password]);
                    Ledger::grantStartingBalance($id);

                    return User::find($id);
                });
            }
            DB::table('users')->where('id', $user->id)->update(['status' => 'active']);
            DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->delete();
            $this->line($user->createToken('loadtest')->plainTextToken);
        }

        return self::SUCCESS;
    }

    private function down(): int
    {
        $ids = DB::table('users')->where('alias', 'like', self::PREFIX.'%')->where('name', 'اختبار ضغط')->pluck('id');
        DB::table('personal_access_tokens')->whereIn('tokenable_id', $ids)->delete();
        foreach (DB::table('orders')->whereIn('user_id', $ids)->whereIn('status', ['open', 'partial'])->get(['id', 'user_id']) as $o) {
            OrderQueue::send(['type' => 'cancel', 'user_id' => $o->user_id, 'order_id' => $o->id]);
        }
        sleep(5);   // let the engine release what those orders held
        $fund = Shares::fund();
        $returned = 0;
        if ($fund !== null) {
            foreach (DB::table('positions')->whereIn('user_id', $ids)->where('qty', '>', 0)->get() as $p) {
                $free = (int) $p->qty - (int) $p->reserved_qty;
                if ($free > 0 && DB::transaction(fn () => Shares::move((int) $p->company_id, (int) $p->user_id, $fund, $free, atMarket: true)) === null) {
                    $returned += $free;
                }
            }
        }
        DB::table('users')->whereIn('id', $ids)->update(['status' => 'suspended']);
        $this->info("retired {$ids->count()} test members, returned $returned shares to the fund");

        return self::SUCCESS;
    }
}
