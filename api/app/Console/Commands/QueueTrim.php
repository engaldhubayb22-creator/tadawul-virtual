<?php

namespace App\Console\Commands;

use App\Services\OrderQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;

/**
 * The engine reads commands from a Redis stream and acknowledges them, but an
 * acknowledged entry stays in the stream. With the bots sending dozens a
 * second that is millions a day, all held in memory. This drops everything
 * the engine has already finished with.
 */
class QueueTrim extends Command
{
    protected $signature = 'queue:trim';

    protected $description = 'Drop the commands the engine has already processed from its Redis stream';

    public function handle(): int
    {
        $redis = Redis::connection('engine')->client();
        $group = null;
        foreach ($redis->xInfo('GROUPS', OrderQueue::STREAM) ?: [] as $g) {
            if (($g['name'] ?? '') === 'engine') {
                $group = $g;
            }
        }
        if (! $group) {
            return self::SUCCESS;   // the engine has never run here
        }
        // Keep whatever was handed to the engine and is still being worked on.
        $pending = $redis->xPending(OrderQueue::STREAM, 'engine');
        $keepFrom = ($pending[0] ?? 0) > 0 ? $pending[1] : $group['last-delivered-id'];
        $dropped = $redis->rawCommand('XTRIM', OrderQueue::STREAM, 'MINID', $keepFrom);
        $this->info("dropped $dropped processed commands, kept from $keepFrom");

        return self::SUCCESS;
    }
}
