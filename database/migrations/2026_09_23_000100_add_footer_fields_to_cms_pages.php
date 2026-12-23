<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cms_pages', function (Blueprint $table): void {
            if (! Schema::hasColumn('cms_pages', 'show_in_footer')) {
                $table->boolean('show_in_footer')->default(false)->after('is_published');
            }

            if (! Schema::hasColumn('cms_pages', 'footer_label')) {
                $table->string('footer_label', 80)->nullable()->after('show_in_footer');
            }
        });

        DB::table('cms_pages')
            ->whereIn('slug', ['privacy-policy', 'terms-of-service', 'dmca', 'help-center', 'data-deletion'])
            ->update(['show_in_footer' => true]);
    }

    public function down(): void
    {
        Schema::table('cms_pages', function (Blueprint $table): void {
            if (Schema::hasColumn('cms_pages', 'footer_label')) {
                $table->dropColumn('footer_label');
            }
            if (Schema::hasColumn('cms_pages', 'show_in_footer')) {
                $table->dropColumn('show_in_footer');
            }
        });
    }
};
