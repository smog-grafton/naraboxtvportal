<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Before public became an object-storage alias, the tracking tables
        // used "public" to mean storage/app/public. Preserve those sources so
        // queued/pending migration rows still read the correct local files.
        if (Schema::hasTable('storage_migration_runs')) {
            DB::table('storage_migration_runs')
                ->where('source_disk', 'public')
                ->update(['source_disk' => 'legacy_public']);
        }

        if (Schema::hasTable('storage_migration_items')) {
            DB::table('storage_migration_items')
                ->where('source_disk', 'public')
                ->update(['source_disk' => 'legacy_public']);
        }
    }

    public function down(): void
    {
        // Do not revert this automatically: after cutover, "public" means
        // object storage and putting legacy rows back would be unsafe.
    }
};
