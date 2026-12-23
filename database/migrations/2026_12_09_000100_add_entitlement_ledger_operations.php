<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * This migration is deliberately additive.  Existing subscriptions and payment
     * records are historical financial evidence and must never be rebuilt here.
     */
    public function up(): void
    {
        if (Schema::hasTable('user_subscriptions')) {
            if (DB::getDriverName() === 'mysql') {
                DB::statement("ALTER TABLE user_subscriptions MODIFY status ENUM('ACTIVE', 'SCHEDULED', 'EXPIRED', 'CANCELLED', 'REVOKED') NOT NULL DEFAULT 'ACTIVE'");
            }

            Schema::table('user_subscriptions', function (Blueprint $table): void {
                if (! Schema::hasColumn('user_subscriptions', 'entitlement_source')) {
                    $table->string('entitlement_source', 32)->default('PAID')->after('transaction_id');
                }
                if (! Schema::hasColumn('user_subscriptions', 'grant_id')) {
                    $table->unsignedBigInteger('grant_id')->nullable()->after('entitlement_source');
                }
                if (! Schema::hasColumn('user_subscriptions', 'revoked_at')) {
                    $table->timestamp('revoked_at')->nullable()->after('expires_at');
                }
            });

            Schema::table('user_subscriptions', function (Blueprint $table): void {
                if (! Schema::hasIndex('user_subscriptions', 'user_subscriptions_effective_idx')) {
                    $table->index(['user_id', 'status', 'started_at', 'expires_at'], 'user_subscriptions_effective_idx');
                }
                if (! Schema::hasIndex('user_subscriptions', 'user_subscriptions_grant_idx')) {
                    $table->index(['grant_id', 'status'], 'user_subscriptions_grant_idx');
                }
            });
        }

        if (! Schema::hasTable('subscription_grants')) {
            Schema::create('subscription_grants', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
                $table->unsignedBigInteger('subscription_plan_id')->index();
                $table->unsignedBigInteger('subscription_id')->nullable()->index();
                $table->unsignedBigInteger('actor_user_id')->nullable()->index();
                $table->string('grant_type', 40)->index();
                $table->string('origin', 40)->default('ADMIN')->index();
                $table->string('idempotency_key', 160)->unique();
                $table->string('external_reference', 255)->nullable()->index();
                $table->text('reason');
                $table->text('administrative_notes')->nullable();
                $table->json('previous_entitlement')->nullable();
                $table->json('resulting_entitlement')->nullable();
                $table->dateTime('starts_at');
                $table->dateTime('expires_at');
                $table->dateTime('revoked_at')->nullable()->index();
                $table->unsignedBigInteger('revoked_by')->nullable()->index();
                $table->text('revocation_reason')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'created_at'], 'subscription_grants_user_created_idx');
            });
        }

        if (! Schema::hasTable('subscription_entitlement_operations')) {
            Schema::create('subscription_entitlement_operations', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
                $table->unsignedBigInteger('user_subscription_id')->nullable()->index();
                $table->unsignedBigInteger('payment_transaction_id')->nullable();
                $table->unsignedBigInteger('subscription_grant_id')->nullable()->index();
                $table->string('operation_type', 32)->index();
                $table->string('operation_key', 191)->unique();
                $table->unsignedInteger('purchased_duration_days')->nullable();
                $table->decimal('payment_amount', 14, 2)->nullable();
                $table->string('currency', 8)->nullable();
                $table->json('plan_snapshot')->nullable();
                $table->dateTime('previous_started_at')->nullable();
                $table->dateTime('previous_expires_at')->nullable();
                $table->dateTime('resulting_started_at')->nullable();
                $table->dateTime('resulting_expires_at')->nullable();
                $table->dateTime('fulfilled_at')->nullable()->index();
                $table->timestamps();
                $table->unique('payment_transaction_id', 'subscription_operations_payment_unique');
                $table->index(['user_id', 'created_at'], 'subscription_operations_user_created_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_entitlement_operations');
        Schema::dropIfExists('subscription_grants');

        if (! Schema::hasTable('user_subscriptions')) {
            return;
        }

        DB::table('user_subscriptions')->where('status', 'SCHEDULED')->update(['status' => 'ACTIVE']);
        DB::table('user_subscriptions')->where('status', 'REVOKED')->update(['status' => 'CANCELLED']);

        Schema::table('user_subscriptions', function (Blueprint $table): void {
            if (Schema::hasIndex('user_subscriptions', 'user_subscriptions_effective_idx')) {
                $table->dropIndex('user_subscriptions_effective_idx');
            }
            if (Schema::hasIndex('user_subscriptions', 'user_subscriptions_grant_idx')) {
                $table->dropIndex('user_subscriptions_grant_idx');
            }
            $columns = array_values(array_filter(['entitlement_source', 'grant_id', 'revoked_at'], fn (string $column) => Schema::hasColumn('user_subscriptions', $column)));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE user_subscriptions MODIFY status ENUM('ACTIVE', 'EXPIRED', 'CANCELLED') NOT NULL DEFAULT 'ACTIVE'");
        }
    }
};
