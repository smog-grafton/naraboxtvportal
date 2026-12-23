<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_platform_policies', function (Blueprint $table): void {
            $table->boolean('restrict_to_uganda')->nullable();
        });
        DB::table('catalog_platform_policies')->where('platform', 'ios')->update([
            'restrict_to_uganda' => DB::raw("CASE WHEN mode = 'restricted_local' OR requires_explicit_eligibility = 1 THEN 1 ELSE 0 END"),
            'version' => DB::raw('version + 1'),
        ]);
    }

    public function down(): void
    {
        Schema::table('catalog_platform_policies', fn (Blueprint $table) => $table->dropColumn('restrict_to_uganda'));
    }
};
