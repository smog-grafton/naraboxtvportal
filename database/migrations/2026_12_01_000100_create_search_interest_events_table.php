<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_interest_events', function (Blueprint $table): void {
            $table->id();
            $table->date('week_start');
            $table->string('entity_type', 12);
            $table->unsignedBigInteger('entity_id');
            $table->char('viewer_hash', 64);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['week_start', 'entity_type', 'entity_id', 'viewer_hash'], 'search_interest_unique');
            $table->index(['week_start', 'entity_type', 'entity_id'], 'search_interest_ranking');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_interest_events');
    }
};
