<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_referral_events', function (Blueprint $table): void {
            $table->uuid('anonymous_click_id')->nullable()->unique()->after('visitor_key');
            $table->string('ip_hash', 64)->nullable()->after('anonymous_click_id');
            $table->string('user_agent_hash', 64)->nullable()->after('ip_hash');
            $table->dateTime('expires_at')->nullable()->after('occurred_at');
            $table->string('attribution_status', 24)->default('open')->after('expires_at');
            $table->index(
                ['ip_hash', 'user_agent_hash', 'attribution_status', 'expires_at'],
                'partner_referral_recovery_idx'
            );
        });

        Schema::table('partners', function (Blueprint $table): void {
            $table->text('suspension_reason')->nullable()->after('suspended_by');
        });
    }

    public function down(): void
    {
        Schema::table('partner_referral_events', function (Blueprint $table): void {
            $table->dropIndex('partner_referral_recovery_idx');
            $table->dropUnique(['anonymous_click_id']);
            $table->dropColumn([
                'anonymous_click_id',
                'ip_hash',
                'user_agent_hash',
                'expires_at',
                'attribution_status',
            ]);
        });

        Schema::table('partners', function (Blueprint $table): void {
            $table->dropColumn('suspension_reason');
        });
    }
};
