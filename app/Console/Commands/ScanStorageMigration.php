<?php

namespace App\Console\Commands;

use App\Services\Storage\LaravelAssetMigrationService;
use Illuminate\Console\Command;

class ScanStorageMigration extends Command
{
    protected $signature = 'storage:migration-scan
        {--category=* : One or more configured storage categories}
        {--public-target= : Logical target key for public assets, e.g. contabo_nb_nbx}
        {--private-target= : Logical target key for private assets, e.g. contabo_nbx}
        {--dry-run : Record an audit-only run that cannot be queued}
        {--no-verify : Do not verify uploaded objects when this run is queued}
        {--delete-local-source : Allow deletion only after every object is verified}';

    protected $description = 'Discover Laravel-owned public storage files and create a durable migration run';

    public function handle(LaravelAssetMigrationService $migration): int
    {
        $run = $migration->scan(
            categories: array_values(array_filter((array) $this->option('category'))),
            dryRun: (bool) $this->option('dry-run'),
            verify: ! (bool) $this->option('no-verify'),
            deleteLocalSource: (bool) $this->option('delete-local-source'),
            publicTargetKey: $this->option('public-target'),
            privateTargetKey: $this->option('private-target'),
        );

        $this->table(['Run', 'Status', 'Files', 'Eligible', 'Skipped', 'Bytes'], [[
            $run->id, $run->status, $run->total_files, $run->eligible_files,
            $run->skipped_files, number_format($run->total_bytes),
        ]]);
        $this->line('No files were copied. Queue this run only after reviewing the tracked items.');

        return self::SUCCESS;
    }
}
