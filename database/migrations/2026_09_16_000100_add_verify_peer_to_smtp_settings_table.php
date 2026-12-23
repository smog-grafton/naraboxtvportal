<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('smtp_settings', function (Blueprint $table): void {
            $table->boolean('smtp_verify_peer')->default(true)->after('encryption');
        });
    }

    public function down(): void
    {
        Schema::table('smtp_settings', function (Blueprint $table): void {
            $table->dropColumn('smtp_verify_peer');
        });
    }
};
