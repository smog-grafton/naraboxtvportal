<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Covers the bounded, most-recent-first preference lookup used by the
     * recommendation endpoint. It is additive and leaves all user history
     * untouched.
     */
    public function up(): void
    {
        Schema::table('watch_history', function (Blueprint $table): void {
            $table->index(['user_id', 'last_watched_at'], 'watch_history_user_last_watched_index');
        });
    }

    public function down(): void
    {
        Schema::table('watch_history', function (Blueprint $table): void {
            $table->dropIndex('watch_history_user_last_watched_index');
        });
    }
};
