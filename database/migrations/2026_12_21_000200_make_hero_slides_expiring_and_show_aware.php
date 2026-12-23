<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hero slides can feature a real TV show (not only a legacy Movie mirror row)
 * and leave the hero automatically: a slide is featured for three days unless
 * an editor picks another end time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hero_slides', function (Blueprint $table) {
            $table->unsignedBigInteger('media_id')->nullable()->change();

            if (! Schema::hasColumn('hero_slides', 'tv_show_id')) {
                $table->foreignId('tv_show_id')->nullable()->after('media_id')
                    ->constrained('tv_shows')->cascadeOnDelete();
                $table->unique('tv_show_id');
            }

            if (! Schema::hasColumn('hero_slides', 'expires_at')) {
                $table->timestamp('expires_at')->nullable()->after('is_active')->index();
            }
        });

        // Existing slides get three days from their last edit, so a slide an
        // editor touched recently keeps its run and stale ones leave the hero.
        DB::table('hero_slides')->whereNull('expires_at')->orderBy('id')->each(function ($slide) {
            $from = $slide->updated_at ?? $slide->created_at ?? now();
            DB::table('hero_slides')->where('id', $slide->id)->update([
                'expires_at' => \Illuminate\Support\Carbon::parse($from)->addDays(3),
            ]);
        });

        // Series chosen through their legacy Movie mirror row point at the real show.
        $mirrors = DB::table('hero_slides')
            ->join('movies', 'movies.id', '=', 'hero_slides.media_id')
            ->whereNull('hero_slides.tv_show_id')
            ->whereRaw("UPPER(REPLACE(COALESCE(movies.media_type, ''), '-', '_')) IN ('SERIES', 'TV_SHOW', 'TVSHOW')")
            ->get(['hero_slides.id as slide_id', 'movies.slug as slug']);

        foreach ($mirrors as $mirror) {
            $showId = DB::table('tv_shows')->where('slug', $mirror->slug)->value('id');
            if ($showId && ! DB::table('hero_slides')->where('tv_show_id', $showId)->exists()) {
                DB::table('hero_slides')->where('id', $mirror->slide_id)->update(['tv_show_id' => $showId]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('hero_slides', function (Blueprint $table) {
            if (Schema::hasColumn('hero_slides', 'tv_show_id')) {
                $table->dropForeign(['tv_show_id']);
                $table->dropUnique(['tv_show_id']);
                $table->dropColumn('tv_show_id');
            }
            if (Schema::hasColumn('hero_slides', 'expires_at')) {
                $table->dropIndex(['expires_at']);
                $table->dropColumn('expires_at');
            }
        });
    }
};
