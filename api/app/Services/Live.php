<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * Tells a member's open pages that their account changed, through the same
 * live feed that carries prices and order updates, so balances and holdings
 * refresh the moment the change is committed rather than on a timer.
 */
class Live
{
    /** @var array<int, float> when each member was last told, so one transaction with several moves tells them once */
    private static array $told = [];

    public static function account(?int ...$userIds): void
    {
        $ids = array_values(array_unique(array_filter($userIds, fn ($id) => $id !== null && $id > 0)));
        if ($ids) {
            // Only once the money has really moved (a rolled-back transaction
            // drops this); at once if no transaction is open.
            DB::afterCommit(fn () => self::tell($ids));
        }
    }

    private static function tell(array $ids): void
    {
        $now = microtime(true);
        try {
            foreach ($ids as $id) {
                if (($now - (self::$told[$id] ?? 0)) < 0.05) {
                    continue;
                }
                self::$told[$id] = $now;
                Redis::connection('engine')->xadd('market:events', '*', ['data' => json_encode(['type' => 'account', 'user_id' => $id])]);
            }
        } catch (\Throwable) {
            // The page still catches up on its slow timer; never fail a money move over a notice.
        }
    }
}
