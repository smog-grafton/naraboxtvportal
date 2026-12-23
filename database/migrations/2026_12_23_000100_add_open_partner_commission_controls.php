<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Commission controls that partners can see in their own portal.
 *
 * - First payment only: a partner earns on the first payment of a viewer they
 *   brought. Payments made before `partner_first_payment_from` keep the old rule.
 * - Rate changes can be open-ended, and an admin can end them early.
 * - A campaign rate counts only after an admin approves it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_settings', function (Blueprint $table): void {
            $table->string('partner_commission_scope', 24)->default('first_payment');
            $table->dateTime('partner_first_payment_from')->nullable();
            $table->unsignedSmallInteger('partner_inactive_after_days')->nullable();
            $table->unsignedSmallInteger('partner_inactive_rate_bps')->nullable();
        });
        DB::table('financial_settings')->update(['partner_first_payment_from' => now()]);

        Schema::table('partners', function (Blueprint $table): void {
            // Null follows the programme rule in financial_settings.
            $table->string('commission_scope', 24)->nullable();
            $table->dateTime('earnings_review_at')->nullable();
            $table->foreignId('earnings_review_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('earnings_review_reason')->nullable();
            // What an applicant told us: where they promote, how many people
            // they reach and how to call them.
            $table->json('application_details')->nullable();
        });

        Schema::table('partner_commission_overrides', function (Blueprint $table): void {
            $table->string('kind', 24)->default('temporary');
            $table->dateTime('ends_at')->nullable()->change();
            $table->string('partner_note', 500)->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('end_reason')->nullable();
        });

        Schema::table('partner_campaigns', function (Blueprint $table): void {
            $table->dateTime('commission_approved_at')->nullable();
            $table->foreignId('commission_approved_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('partner_campaigns', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('commission_approved_by');
            $table->dropColumn('commission_approved_at');
        });

        DB::table('partner_commission_overrides')->whereNull('ends_at')->update([
            'ends_at' => DB::raw('COALESCE(ended_at, CURRENT_TIMESTAMP)'),
        ]);
        Schema::table('partner_commission_overrides', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('ended_by');
            $table->dropColumn(['kind', 'partner_note', 'ended_at', 'end_reason']);
            $table->dateTime('ends_at')->nullable(false)->change();
        });

        Schema::table('partners', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('earnings_review_by');
            $table->dropColumn(['commission_scope', 'earnings_review_at', 'earnings_review_reason', 'application_details']);
        });

        Schema::table('financial_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'partner_commission_scope', 'partner_first_payment_from',
                'partner_inactive_after_days', 'partner_inactive_rate_bps',
            ]);
        });
    }
};
