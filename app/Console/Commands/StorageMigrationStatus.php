<?php

namespace App\Console\Commands;

use App\Models\StorageMigrationRun;
use App\Services\Storage\LaravelAssetMigrationService;
use Illuminate\Console\Command;

class StorageMigrationStatus extends Command
{
    protected $signature = 'storage:migration-status {run? : Optional storage migration run ID}';

    protected $description = 'Show progress for Laravel asset storage migration runs';

    public function handle(LaravelAssetMigrationService $migration): int
    {
        $query = StorageMigrationRun::query()->latest('id');
        if ($this->argument('run')) {
            $query->whereKey((int) $this->argument('run'));
        }

        $rows = $query->limit(20)->get()->map(function (StorageMigrationRun $run) use ($migration): array {
            $run = $migration->refreshRun($run);

            return [$run->id, $run->status, $run->successful_files, $run->eligible_files, $run->failed_files, $run->skipped_files, number_format($run->transferred_bytes)];
        })->all();
        $this->table(['Run', 'Status', 'Verified', 'Eligible', 'Failed', 'Skipped', 'Transferred bytes'], $rows);

        return self::SUCCESS;
    }
}
