<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_migration_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('source_disk');
            $table->string('public_destination_disk');
            $table->string('private_destination_disk');
            $table->string('status')->default('scanned');
            $table->json('options')->nullable();
            $table->unsignedInteger('total_files')->default(0);
            $table->unsignedInteger('eligible_files')->default(0);
            $table->unsignedInteger('processed_files')->default(0);
            $table->unsignedInteger('successful_files')->default(0);
            $table->unsignedInteger('failed_files')->default(0);
            $table->unsignedInteger('skipped_files')->default(0);
            $table->unsignedBigInteger('total_bytes')->default(0);
            $table->unsignedBigInteger('transferred_bytes')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('storage_migration_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('storage_migration_run_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source_disk');
            $table->string('destination_disk')->nullable();
            $table->string('category')->nullable();
            $table->string('visibility')->default('public');
            $table->string('source_path');
            $table->string('destination_path')->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('checksum', 64)->nullable();
            $table->string('status')->default('pending');
            $table->string('verification_status')->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('migrated_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->unique(['source_disk', 'source_path']);
            $table->index(['storage_migration_run_id', 'status']);
            $table->index(['category', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_migration_items');
        Schema::dropIfExists('storage_migration_runs');
    }
};
