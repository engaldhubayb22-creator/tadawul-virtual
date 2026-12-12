<?php

namespace App\Console\Commands;

use App\Services\RealHistory;
use Illuminate\Console\Command;

class MarketRealHistory extends Command
{
    protected $signature = 'market:real-history {--pending : only say whether the switch is still to be done (exit 0 when it is)}';

    protected $description = 'One-time: list every real Saudi company with its daily history and restart the market from the real closing prices. Stop the engine and the bots first.';

    public function handle(): int
    {
        if (RealHistory::done()) {
            $this->info('real history is already loaded');

            return $this->option('pending') ? self::FAILURE : self::SUCCESS;
        }
        if ($this->option('pending')) {
            return self::SUCCESS;
        }
        $done = RealHistory::load(null, null, fn (string $line) => $this->line(date('H:i:s').' '.$line));
        $this->info("companies {$done['companies']} ({$done['added']} new), daily bars {$done['bars']}, last real day {$done['last_day']}");

        return self::SUCCESS;
    }
}
