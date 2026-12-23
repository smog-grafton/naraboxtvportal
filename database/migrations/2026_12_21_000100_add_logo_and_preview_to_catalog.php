<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Title logos (transparent wordmarks, usually from TMDB) and short muted
 * preview clips for the TV home and detail screens.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['movies', 'tv_shows'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (! Schema::hasColumn($tableName, 'logo')) {
                    $table->string('logo', 1024)->nullable()->after('backdrop');
                }
                if (! Schema::hasColumn($tableName, 'preview_url')) {
                    $table->string('preview_url', 2048)->nullable()->after('logo');
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['movies', 'tv_shows'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                foreach (['preview_url', 'logo'] as $column) {
                    if (Schema::hasColumn($tableName, $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
