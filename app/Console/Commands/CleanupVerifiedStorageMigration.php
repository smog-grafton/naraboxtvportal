<?php

namespace App\Console\Commands;

use App\Models\StorageMigrationItem;
use App\Models\StorageMigrationRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class CleanupVerifiedStorageMigration extends Command
{
    protected $signature = 'storage:migration-cleanup
        {run : Storage migration run ID}
        {--confirm : Required before any verified local source is removed}';

    protected $description = 'Remove only verified local Laravel assets from one reviewed migration run';

    public function handle(): int
    {
        if (! $this->option('confirm')) {
            $this->error('Nothing was deleted. Re-run with --confirm only after reviewing the verified item list.');

            return self::FAILURE;
        }

        $run = StorageMigrationRun::query()->findOrFail((int) $this->argument('run'));
        if ($run->items()->where('status', StorageMigrationItem::VERIFIED)->whereNull('destination_target_key')->exists()) {
            $this->error('Refusing cleanup because a verified item does not retain its logical object-storage target. Re-scan it with the current migration tool.');

            return self::FAILURE;
        }
        if ($run->source_disk === $run->public_destination_disk || $run->source_disk === $run->private_destination_disk) {
            $this->error('Refusing cleanup because this run does not have distinct object-storage destinations.');

            return self::FAILURE;
        }

        $deleted = 0;
        $run->items()->where('status', StorageMigrationItem::VERIFIED)->orderBy('id')
            ->each(function (StorageMigrationItem $item) use (&$deleted): void {
                $source = Storage::disk($item->source_disk);
                if ($source->exists($item->source_path)) {
                    $source->delete($item->source_path);
                    $deleted++;
                }
            });

        $this->info("Deleted {$deleted} verified local source file(s) from run #{$run->id}.");

        return self::SUCCESS;
    }
}
