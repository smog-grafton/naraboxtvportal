<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storage_migration_runs', function (Blueprint $table): void {
            $table->string('public_destination_target_key')->nullable()->after('source_disk');
            $table->string('private_destination_target_key')->nullable()->after('public_destination_disk');
        });

        Schema::table('storage_migration_items', function (Blueprint $table): void {
            $table->string('destination_target_key')->nullable()->after('source_disk');
            $table->index(['destination_target_key', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('storage_migration_items', function (Blueprint $table): void {
            $table->dropIndex(['destination_target_key', 'status']);
            $table->dropColumn('destination_target_key');
        });

        Schema::table('storage_migration_runs', function (Blueprint $table): void {
            $table->dropColumn(['public_destination_target_key', 'private_destination_target_key']);
        });
    }
};
