<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which titles an intro plays before, and how often one viewer sees it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('player_intros', function (Blueprint $table): void {
            if (! Schema::hasColumn('player_intros', 'plays_before')) {
                $table->string('plays_before', 20)->default('all')->after('video_path_small');
            }
            if (! Schema::hasColumn('player_intros', 'frequency')) {
                $table->string('frequency', 20)->default('always')->after('plays_before');
            }
        });
    }

    public function down(): void
    {
        Schema::table('player_intros', function (Blueprint $table): void {
            $table->dropColumn(['plays_before', 'frequency']);
        });
    }
};
