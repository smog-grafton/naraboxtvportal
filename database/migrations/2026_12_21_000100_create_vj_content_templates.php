<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reusable VJ templates, a per-title source-defaults snapshot, queued TMDB
 * enrichment status and TMDB person identity for actors.
 *
 * Every change is additive and nullable. No existing title, source, price or
 * duplicate row is rewritten, so the migration cannot fail on legacy data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vj_id')->constrained('vjs')->cascadeOnDelete();
            $table->string('name', 120);
            // movie | tv | both
            $table->string('scope', 16)->default('both');
            $table->json('settings');
            $table->boolean('is_default')->default(false);
            // Deterministic tie-break when concurrent default changes race.
            $table->timestamp('default_set_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['vj_id', 'archived_at']);
        });

        Schema::create('content_enrichments', function (Blueprint $table) {
            $table->id();
            $table->string('enrichable_type');
            $table->unsignedBigInteger('enrichable_id');
            $table->string('provider', 32)->default('tmdb');
            $table->unsignedInteger('tmdb_id')->nullable();
            // pending | running | completed | failed
            $table->string('status', 32)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->json('options')->nullable();
            $table->json('summary')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['enrichable_type', 'enrichable_id', 'provider'], 'content_enrichments_target_unique');
        });

        foreach (['movies', 'tv_shows'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreignId('content_template_id')->nullable()->constrained('content_templates')->nullOnDelete();
                $table->json('source_defaults')->nullable();
            });
        }

        Schema::table('actors', function (Blueprint $table) {
            $table->unsignedInteger('tmdb_person_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('actors', function (Blueprint $table) {
            $table->dropUnique(['tmdb_person_id']);
            $table->dropColumn('tmdb_person_id');
        });

        foreach (['movies', 'tv_shows'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropConstrainedForeignId('content_template_id');
                $table->dropColumn('source_defaults');
            });
        }

        Schema::dropIfExists('content_enrichments');
        Schema::dropIfExists('content_templates');
    }
};
