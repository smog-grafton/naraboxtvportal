<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('managed_storage_targets', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->string('label');
            $table->string('provider')->default('s3_compatible');
            $table->string('endpoint');
            $table->string('region')->default('auto');
            $table->string('bucket');
            $table->string('public_url');
            $table->string('path_prefix')->default('videos');
            $table->text('access_key')->nullable();
            $table->text('secret_key')->nullable();
            $table->boolean('use_path_style_endpoint')->default(true);
            $table->boolean('enabled')->default(true);
            $table->boolean('writable')->default(true);
            $table->unsignedInteger('priority')->default(100);
            $table->unsignedBigInteger('capacity_bytes')->default(0);
            $table->decimal('reserve_percent', 5, 2)->default(10);
            $table->unsignedBigInteger('known_used_bytes')->default(0);
            $table->timestamp('known_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('managed_storage_targets');
    }
};
