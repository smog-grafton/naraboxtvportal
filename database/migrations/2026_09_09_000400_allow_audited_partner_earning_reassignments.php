<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_earnings', function (Blueprint $table): void {
            $table->index('transaction_id', 'partner_earnings_transaction_id_index');
        });
        Schema::table('partner_earnings', function (Blueprint $table): void {
            $table->dropUnique(['transaction_id']);
        });
    }

    public function down(): void
    {
        Schema::table('partner_earnings', function (Blueprint $table): void {
            $table->unique('transaction_id');
        });
        Schema::table('partner_earnings', function (Blueprint $table): void {
            $table->dropIndex('partner_earnings_transaction_id_index');
        });
    }
};
