<?php

namespace App\Jobs;

use App\Services\Storage\LaravelAssetMigrationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class MigrateLaravelAsset implements ShouldQueue, \Illuminate\Contracts\Queue\ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    public int $uniqueFor = 86400;

    public function __construct(public readonly int $itemId)
    {
        $this->onQueue('asset-migration');
    }

    public function uniqueId(): string
    {
        return (string) $this->itemId;
    }

    public function handle(LaravelAssetMigrationService $migration): void
    {
        $migration->migrateQueuedItem($this->itemId);
    }
}
