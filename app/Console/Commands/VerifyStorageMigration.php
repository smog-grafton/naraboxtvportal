<?php

namespace App\Console\Commands;

use App\Models\StorageMigrationItem;
use App\Models\StorageMigrationRun;
use App\Services\Storage\LaravelAssetMigrationService;
use Illuminate\Console\Command;

class VerifyStorageMigration extends Command
{
    protected $signature = 'storage:migration-verify {run : Storage migration run ID}';

    protected $description = 'Verify destination existence and object size for a Laravel asset migration run';

    public function handle(LaravelAssetMigrationService $migration): int
    {
        $run = StorageMigrationRun::query()->findOrFail((int) $this->argument('run'));
        $checked = 0;
        $run->items()->whereIn('status', [StorageMigrationItem::MIGRATED, StorageMigrationItem::VERIFIED])
            ->orderBy('id')->each(function (StorageMigrationItem $item) use ($migration, &$checked): void {
                $migration->verify($item);
                $checked++;
            });
        $run = $migration->refreshRun($run);
        $this->info("Verified {$checked} item(s): {$run->successful_files} verified, {$run->failed_files} failed.");

        return $run->failed_files > 0 ? self::FAILURE : self::SUCCESS;
    }
}
