<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The logo intro the website plays before a film or episode starts. Starts with
 * the New Year 2027 intro (until the end of 10 January, Kampala time) and the
 * standard intro that takes over from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('player_intros')) {
            return;
        }

        Schema::create('player_intros', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('built_in', 40)->nullable();
            $table->string('video_path', 1024)->nullable();
            $table->string('video_path_small', 1024)->nullable();
            $table->timestampTz('starts_at')->nullable()->index();
            $table->timestampTz('ends_at')->nullable()->index();
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });

        $now = now();
        DB::table('player_intros')->insert([
            [
                'name' => 'NaraBox TV intro',
                'built_in' => 'standard',
                'starts_at' => null,
                'ends_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Happy New Year 2027',
                'built_in' => 'new_year_2027',
                'starts_at' => null,
                // Midnight at the end of 10 January in Kampala (UTC+3).
                'ends_at' => '2027-01-10 21:00:00',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        Cache::forever('operations:revision', ((int) Cache::get('operations:revision', 1)) + 1);
    }

    public function down(): void
    {
        Schema::dropIfExists('player_intros');
    }
};
