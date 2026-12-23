<?php

namespace App\Console\Commands;

use App\Models\StorageMigrationRun;
use App\Services\Storage\LaravelAssetMigrationService;
use Illuminate\Console\Command;

class QueueStorageMigration extends Command
{
    protected $signature = 'storage:migrate {run : Storage migration run ID}';

    protected $description = 'Queue all pending/failed items from a reviewed Laravel asset migration run';

    public function handle(LaravelAssetMigrationService $migration): int
    {
        $run = StorageMigrationRun::query()->findOrFail((int) $this->argument('run'));
        $migration->queue($run);
        $this->info("Queued storage migration run #{$run->id}. Run a queue worker or configured cron worker to process it.");

        return self::SUCCESS;
    }
}
