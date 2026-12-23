<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_earnings', function (Blueprint $table): void {
            $table->foreignId('viewer_user_id')
                ->nullable()
                ->after('user_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->index(['partner_id', 'viewer_user_id', 'earned_at'], 'partner_earning_viewer_idx');
        });

        DB::table('partner_earnings')
            ->select(['id', 'transaction_id'])
            ->orderBy('id')
            ->chunkById(500, function ($earnings): void {
                $viewerByTransaction = DB::table('payment_transactions')
                    ->whereIn('id', $earnings->pluck('transaction_id'))
                    ->pluck('user_id', 'id');

                foreach ($earnings as $earning) {
                    $viewerId = $viewerByTransaction[$earning->transaction_id] ?? null;
                    if ($viewerId) {
                        DB::table('partner_earnings')
                            ->where('id', $earning->id)
                            ->update(['viewer_user_id' => $viewerId]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('partner_earnings', function (Blueprint $table): void {
            $table->dropForeign(['viewer_user_id']);
            $table->dropIndex('partner_earning_viewer_idx');
            $table->dropColumn('viewer_user_id');
        });
    }
};
