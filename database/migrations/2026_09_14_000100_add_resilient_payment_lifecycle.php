<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_transactions')) {
            return;
        }

        Schema::table('payment_transactions', function (Blueprint $table): void {
            if (! Schema::hasColumn('payment_transactions', 'local_status')) {
                $table->string('local_status', 24)->default('waiting')->after('status');
            }
            if (! Schema::hasColumn('payment_transactions', 'provider_status')) {
                $table->string('provider_status', 32)->nullable()->after('local_status');
            }
            if (! Schema::hasColumn('payment_transactions', 'provider_status_code')) {
                $table->string('provider_status_code', 64)->nullable()->after('provider_status');
            }
            if (! Schema::hasColumn('payment_transactions', 'provider_status_message')) {
                $table->string('provider_status_message', 255)->nullable()->after('provider_status_code');
            }
            if (! Schema::hasColumn('payment_transactions', 'fulfillment_status')) {
                $table->string('fulfillment_status', 24)->default('pending')->after('access_granted_at');
            }
            if (! Schema::hasColumn('payment_transactions', 'reconciliation_attempts')) {
                $table->unsignedInteger('reconciliation_attempts')->default(0)->after('fulfillment_status');
            }
            if (! Schema::hasColumn('payment_transactions', 'last_reconciled_at')) {
                $table->timestamp('last_reconciled_at')->nullable()->after('reconciliation_attempts');
            }
            if (! Schema::hasColumn('payment_transactions', 'next_reconciliation_at')) {
                $table->timestamp('next_reconciliation_at')->nullable()->after('last_reconciled_at');
            }
            if (! Schema::hasColumn('payment_transactions', 'callback_received_at')) {
                $table->timestamp('callback_received_at')->nullable()->after('next_reconciliation_at');
            }
            if (! Schema::hasColumn('payment_transactions', 'stale_at')) {
                $table->timestamp('stale_at')->nullable()->after('callback_received_at');
            }
            if (! Schema::hasColumn('payment_transactions', 'completed_at')) {
                $table->timestamp('completed_at')->nullable()->after('stale_at');
            }
            if (! Schema::hasColumn('payment_transactions', 'retry_of_transaction_id')) {
                $table->unsignedBigInteger('retry_of_transaction_id')->nullable()->after('completed_at');
            }
            if (! Schema::hasColumn('payment_transactions', 'duplicate_of_transaction_id')) {
                $table->unsignedBigInteger('duplicate_of_transaction_id')->nullable()->after('retry_of_transaction_id');
            }
        });

        Schema::table('payment_transactions', function (Blueprint $table): void {
            $table->index(['local_status', 'next_reconciliation_at'], 'pt_local_reconcile_idx');
            $table->index(['provider_status', 'status'], 'pt_provider_status_idx');
            $table->index(['fulfillment_status', 'status'], 'pt_fulfillment_status_idx');
            $table->index('retry_of_transaction_id', 'pt_retry_of_idx');
            $table->index('duplicate_of_transaction_id', 'pt_duplicate_of_idx');
        });

        // Backfill only local metadata. The legacy provider-facing status is deliberately
        // untouched, especially for historical PENDING rows whose outcome is uncertain.
        DB::table('payment_transactions')
            ->where('status', 'SUCCESS')
            ->update(['local_status' => 'successful']);
        DB::table('payment_transactions')
            ->where('status', 'FAILED')
            ->update(['local_status' => 'failed']);
        DB::table('payment_transactions')
            ->where('status', 'CANCELLED')
            ->update(['local_status' => 'failed']);
        DB::table('payment_transactions')
            ->where('status', 'PENDING')
            ->update([
                'local_status' => 'waiting',
                'next_reconciliation_at' => now(),
            ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('payment_transactions')) {
            return;
        }

        Schema::table('payment_transactions', function (Blueprint $table): void {
            foreach ([
                'pt_local_reconcile_idx',
                'pt_provider_status_idx',
                'pt_fulfillment_status_idx',
                'pt_retry_of_idx',
                'pt_duplicate_of_idx',
            ] as $index) {
                try {
                    $table->dropIndex($index);
                } catch (Throwable) {
                    // Keep rollback safe across installations with partial schema history.
                }
            }

            $columns = array_values(array_filter([
                'local_status', 'provider_status', 'provider_status_code',
                'provider_status_message', 'fulfillment_status', 'reconciliation_attempts',
                'last_reconciled_at', 'next_reconciliation_at', 'callback_received_at',
                'stale_at', 'completed_at', 'retry_of_transaction_id', 'duplicate_of_transaction_id',
            ], fn (string $column): bool => Schema::hasColumn('payment_transactions', $column)));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
