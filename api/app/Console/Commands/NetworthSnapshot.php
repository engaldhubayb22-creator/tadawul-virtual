<?php

namespace App\Console\Commands;

use App\Services\Networth;
use Illuminate\Console\Command;

class NetworthSnapshot extends Command
{
    protected $signature = 'networth:snapshot';

    protected $description = 'Record what every member is worth today, for the gains lists';

    public function handle(): int
    {
        $this->info('members: '.Networth::snapshot());

        return self::SUCCESS;
    }
}
