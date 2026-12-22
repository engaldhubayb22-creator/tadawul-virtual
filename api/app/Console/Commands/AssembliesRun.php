<?php

namespace App\Console\Commands;

use App\Services\Assemblies;
use Illuminate\Console\Command;

class AssembliesRun extends Command
{
    protected $signature = 'assemblies:run';

    protected $description = 'Move each open general assembly on: count votes, entitle holders, add bonus shares, pay dividends';

    public function handle(): int
    {
        Assemblies::run();

        return self::SUCCESS;
    }
}
