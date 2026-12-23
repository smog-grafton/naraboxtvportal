<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Retain the existing TV tables and IDs used by checkout handoffs.
        Schema::table('tv_devices', function (Blueprint $table) {
            $table->dropUnique(['device_identifier']);
            $table->unique(['user_id', 'device_identifier']);
            $table->string('device_type', 32)->default('unknown');
            $table->timestamp('revoked_at')->nullable()->index();
        });
        Schema::create('device_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tv_device_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('legacy_token_id')->nullable()->unique();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_refreshed_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'revoked_at']);
        });
        Schema::table('tv_device_codes', function (Blueprint $table) {
            // Old MySQL TIMESTAMP definitions could extend expiry on each poll.
            $table->dateTime('expires_at')->change();
            $table->foreignId('approved_by_device_id')->nullable()->constrained('tv_devices')->nullOnDelete();
        });
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->boolean('device_pairing_enabled')->default(true);
            // NULL means unlimited. Do not invent limits for existing paid plans.
            $table->unsignedInteger('max_linked_devices')->nullable();
            $table->unsignedInteger('max_concurrent_streams')->nullable();
            $table->boolean('subscription_sharing_enabled')->default(false);
            $table->unsignedInteger('max_shared_members')->default(0);
        });
        Schema::create('subscription_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('user_subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 16)->default('ACTIVE');
            $table->timestamps();
        });
        Schema::create('subscription_group_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 16)->default('INVITED');
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::table('playback_sessions', function (Blueprint $table) {
            $table->uuid('device_session_id')->nullable()->index();
            $table->foreignId('stream_owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('lease_expires_at')->nullable();
            $table->index(['stream_owner_user_id', 'lease_expires_at'], 'playback_stream_leases');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('tv_devices')->select('device_identifier')->groupBy('device_identifier')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new \RuntimeException('Cannot restore global installation uniqueness while multiple accounts share installations. Keep the additive schema and roll back application code instead.');
        }
        Schema::table('playback_sessions', function (Blueprint $table) {
            $table->dropIndex('playback_stream_leases');
            $table->dropConstrainedForeignId('stream_owner_user_id');
            $table->dropColumn(['device_session_id', 'lease_expires_at']);
        });
        Schema::dropIfExists('subscription_group_members');
        Schema::dropIfExists('subscription_groups');
        Schema::table('subscription_plans', fn (Blueprint $table) => $table->dropColumn([
            'device_pairing_enabled', 'max_linked_devices', 'max_concurrent_streams',
            'subscription_sharing_enabled', 'max_shared_members',
        ]));
        Schema::table('tv_device_codes', fn (Blueprint $table) => $table->dropConstrainedForeignId('approved_by_device_id'));
        Schema::dropIfExists('device_sessions');
        Schema::table('tv_devices', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'device_identifier']);
            $table->unique('device_identifier');
            $table->dropColumn(['device_type', 'revoked_at']);
        });
    }
};
