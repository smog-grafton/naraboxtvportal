<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_settings', function (Blueprint $table): void {
            if (! Schema::hasColumn('financial_settings', 'partner_withdrawal_fee_bps')) {
                $table->unsignedSmallInteger('partner_withdrawal_fee_bps')->default(1000);
            }
            if (! Schema::hasColumn('financial_settings', 'creator_withdrawal_fee_bps')) {
                $table->unsignedSmallInteger('creator_withdrawal_fee_bps')->default(1000);
            }
            if (! Schema::hasColumn('financial_settings', 'partner_min_withdrawal_minor')) {
                $table->unsignedBigInteger('partner_min_withdrawal_minor')->default(10000);
            }
            if (! Schema::hasColumn('financial_settings', 'creator_min_withdrawal_minor')) {
                $table->unsignedBigInteger('creator_min_withdrawal_minor')->default(10000);
            }
            if (! Schema::hasColumn('financial_settings', 'partner_max_withdrawal_minor')) {
                $table->unsignedBigInteger('partner_max_withdrawal_minor')->nullable();
            }
            if (! Schema::hasColumn('financial_settings', 'creator_max_withdrawal_minor')) {
                $table->unsignedBigInteger('creator_max_withdrawal_minor')->nullable();
            }
            if (! Schema::hasColumn('financial_settings', 'partner_withdrawals_enabled')) {
                $table->boolean('partner_withdrawals_enabled')->default(true);
            }
            if (! Schema::hasColumn('financial_settings', 'creator_withdrawals_enabled')) {
                $table->boolean('creator_withdrawals_enabled')->default(true);
            }
            if (! Schema::hasColumn('financial_settings', 'withdrawal_cooldown_minutes')) {
                $table->unsignedInteger('withdrawal_cooldown_minutes')->default(0);
            }
            if (! Schema::hasColumn('financial_settings', 'maximum_pending_withdrawals')) {
                $table->unsignedTinyInteger('maximum_pending_withdrawals')->default(1);
            }
        });

        Schema::table('creator_withdrawal_requests', function (Blueprint $table): void {
            if (! Schema::hasColumn('creator_withdrawal_requests', 'fee_type')) {
                $table->string('fee_type', 20)->default('percentage');
            }
            if (! Schema::hasColumn('creator_withdrawal_requests', 'fee_rate_bps')) {
                $table->unsignedSmallInteger('fee_rate_bps')->default(0);
            }
            if (! Schema::hasColumn('creator_withdrawal_requests', 'fee_amount_minor')) {
                $table->unsignedBigInteger('fee_amount_minor')->default(0);
            }
            if (! Schema::hasColumn('creator_withdrawal_requests', 'net_amount_minor')) {
                $table->unsignedBigInteger('net_amount_minor')->default(0);
            }
            if (! Schema::hasColumn('creator_withdrawal_requests', 'payout_snapshot')) {
                $table->text('payout_snapshot')->nullable();
            }
            if (! Schema::hasColumn('creator_withdrawal_requests', 'external_id')) {
                $table->string('external_id')->nullable()->unique();
            }
            if (! Schema::hasColumn('creator_withdrawal_requests', 'manual_payment_amount_minor')) {
                $table->unsignedBigInteger('manual_payment_amount_minor')->nullable();
            }
            if (! Schema::hasColumn('creator_withdrawal_requests', 'manual_payment_method')) {
                $table->string('manual_payment_method', 40)->nullable();
            }
            if (! Schema::hasColumn('creator_withdrawal_requests', 'manual_payment_reference')) {
                $table->string('manual_payment_reference')->nullable();
            }
            if (! Schema::hasColumn('creator_withdrawal_requests', 'manual_paid_by')) {
                $table->foreignId('manual_paid_by')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('creator_withdrawal_requests', 'manual_paid_at')) {
                $table->timestamp('manual_paid_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        // Financial and payout history is intentionally not destructively removed.
    }
};
