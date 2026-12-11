<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The market maker replaces its quotes every second, which leaves millions of
 * cancelled orders that never traded. Nothing reads them, and left alone they
 * fill the disk and slow every query. This walks the table in order of id and
 * removes them a slice at a time.
 */
class OrdersPrune extends Command
{
    protected $signature = 'orders:prune {--seconds=40 : how long one run may work} {--batch=50000}';

    protected $description = 'Delete the bots\' old orders that were cancelled or expired without trading';

    public function handle(): int
    {
        $until = microtime(true) + (int) $this->option('seconds');
        $batch = max(1, (int) $this->option('batch'));
        $cursor = (int) json_decode(DB::table('settings')->where('key', 'orders_prune_cursor')->value('value') ?? '0');
        $deleted = 0;

        do {
            $row = DB::selectOne("
                WITH batch AS (SELECT id FROM orders WHERE id > ? ORDER BY id LIMIT ?),
                gone AS (
                    DELETE FROM orders o USING batch b
                    WHERE o.id = b.id AND o.status IN ('cancelled', 'expired', 'rejected') AND o.filled_qty = 0
                      AND o.updated_at < now() - interval '2 hours'
                      AND o.user_id IN (SELECT id FROM users WHERE role = 'bot')
                    RETURNING 1)
                SELECT (SELECT max(id) FROM batch) AS last, (SELECT count(*) FROM batch) AS seen,
                       (SELECT count(*) FROM gone) AS gone", [$cursor, $batch]);
            $deleted += $row->gone;
            // Past the end: start again from the oldest order next time.
            $cursor = $row->seen < $batch ? 0 : (int) $row->last;
            DB::statement("INSERT INTO settings (key, value) VALUES ('orders_prune_cursor', to_jsonb(?::bigint))
                ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()", [$cursor]);
        } while ($cursor !== 0 && microtime(true) < $until);

        $this->info("deleted $deleted orders, cursor at $cursor");

        return self::SUCCESS;
    }
}
