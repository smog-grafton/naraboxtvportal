<?php

namespace App\Console\Commands;

use App\Models\StorageMigrationItem;
use App\Models\StorageMigrationRun;
use App\Services\Storage\LaravelAssetMigrationService;
use Illuminate\Console\Command;

class RetryStorageMigration extends Command
{
    protected $signature = 'storage:migration-retry {run : Storage migration run ID}';

    protected $description = 'Mark failed Laravel asset migration items pending and queue them again';

    public function handle(LaravelAssetMigrationService $migration): int
    {
        $run = StorageMigrationRun::query()->findOrFail((int) $this->argument('run'));
        $count = $run->items()->where('status', StorageMigrationItem::FAILED)->update([
            'status' => StorageMigrationItem::PENDING,
            'verification_status' => 'pending',
            'last_error' => null,
        ]);
        $migration->queue($run->fresh());
        $this->info("Queued {$count} failed item(s) from run #{$run->id}.");

        return self::SUCCESS;
    }
}
