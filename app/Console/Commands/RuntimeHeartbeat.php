<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class RuntimeHeartbeat extends Command
{
    protected $signature = 'runtime:heartbeat';
    protected $description = 'Record the scheduler heartbeat in the shared cache';

    public function handle(): int
    {
        Cache::put('runtime:scheduler', now()->toIso8601String(), 3600);

        return self::SUCCESS;
    }
}
