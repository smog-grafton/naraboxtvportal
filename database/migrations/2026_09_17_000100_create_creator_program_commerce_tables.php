<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('creator_processing_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->unsignedSmallInteger('maximum_resolution')->default(720);
            $table->boolean('fast_start')->default(true);
            $table->boolean('hls_enabled')->default(false);
            $table->boolean('enhanced_streaming')->default(false);
            $table->json('encoder_options')->nullable();
            $table->boolean('is_creator_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('creator_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->unsignedBigInteger('monthly_price_minor')->default(0);
            $table->unsignedSmallInteger('creator_share_bps')->default(7000);
            $table->unsignedSmallInteger('narabox_share_bps')->default(3000);
            $table->string('processing_priority')->default('standard');
            $table->foreignId('default_processing_profile_id')
                ->nullable()
                ->constrained('creator_processing_profiles')
                ->nullOnDelete();
            $table->unsignedInteger('active_title_limit')->nullable();
            $table->unsignedTinyInteger('concurrent_processing_limit')->default(1);
            $table->unsignedBigInteger('storage_allowance_bytes')->nullable();
            $table->boolean('advanced_analytics')->default(false);
            $table->boolean('campaign_tools')->default(false);
            $table->boolean('enhanced_processing_eligibility')->default(false);
            $table->boolean('managed_assistance_eligibility')->default(true);
            $table->boolean('is_active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('creator_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('creator_plan_id')->constrained('creator_plans')->restrictOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('status', 30)->default('pending');
            $table->unsignedBigInteger('amount_paid_minor')->default(0);
            $table->string('payment_reference')->nullable()->unique();
            $table->boolean('auto_renew')->default(false);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'expires_at']);
        });

        Schema::create('creator_processing_addons', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('price_minor')->default(0);
            $table->foreignId('processing_profile_id')
                ->nullable()
                ->constrained('creator_processing_profiles')
                ->nullOnDelete();
            $table->decimal('storage_multiplier', 6, 2)->default(1);
            $table->boolean('is_enabled')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('creator_assistance_services', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->unsignedBigInteger('fee_minor')->default(0);
            $table->boolean('is_enabled')->default(true);
            $table->text('description')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('creator_assistance_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('creator_assistance_service_id')->nullable();
            $table->foreign('creator_assistance_service_id', 'car_service_fk')
                ->references('id')->on('creator_assistance_services')->nullOnDelete();
            $table->nullableMorphs('content');
            $table->foreignId('vj_id')->nullable()->constrained('vjs')->nullOnDelete();
            $table->unsignedBigInteger('creator_processing_addon_id')->nullable();
            $table->foreign('creator_processing_addon_id', 'car_addon_fk')
                ->references('id')->on('creator_processing_addons')->nullOnDelete();
            $table->string('title');
            $table->unsignedSmallInteger('year')->nullable();
            $table->text('telegram_url')->nullable();
            $table->text('video_url')->nullable();
            $table->text('notes')->nullable();
            $table->json('requested_monetization')->nullable();
            $table->json('subscription_plan_ids')->nullable();
            $table->unsignedBigInteger('fee_minor')->default(0);
            $table->string('status', 30)->default('submitted');
            $table->text('admin_notes')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::create('creator_program_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->unique();
            $table->string('label');
            $table->json('value')->nullable();
            $table->text('description')->nullable();
            $table->string('group_name')->default('general');
            $table->timestamps();
        });

        Schema::create('creator_policy_violations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('reason');
            $table->unsignedTinyInteger('strikes')->default(1);
            $table->string('status', 30)->default('active');
            $table->timestamp('suspension_ends_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::create('creator_commission_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->nullableMorphs('content');
            $table->unsignedSmallInteger('creator_share_bps');
            $table->unsignedSmallInteger('narabox_share_bps');
            $table->text('reason');
            $table->boolean('is_active')->default(true);
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_until')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'is_active']);
        });

        Schema::table('creator_content_submissions', function (Blueprint $table): void {
            if (! Schema::hasColumn('creator_content_submissions', 'creator_processing_profile_id')) {
                $table->unsignedBigInteger('creator_processing_profile_id')->nullable()->after('submission_source');
                $table->foreign('creator_processing_profile_id', 'ccs_processing_profile_fk')
                    ->references('id')->on('creator_processing_profiles')->nullOnDelete();
            }
            if (! Schema::hasColumn('creator_content_submissions', 'creator_processing_addon_id')) {
                $table->unsignedBigInteger('creator_processing_addon_id')->nullable()->after('creator_processing_profile_id');
                $table->foreign('creator_processing_addon_id', 'ccs_processing_addon_fk')
                    ->references('id')->on('creator_processing_addons')->nullOnDelete();
            }
        });

        Schema::table('creator_earnings', function (Blueprint $table): void {
            if (! Schema::hasColumn('creator_earnings', 'earning_type')) {
                $table->string('earning_type', 40)->default('movie_sale')->after('transaction_id');
            }
            if (! Schema::hasColumn('creator_earnings', 'commissionable_amount_minor')) {
                $table->unsignedBigInteger('commissionable_amount_minor')->nullable()->after('gross_amount_minor');
            }
            if (! Schema::hasColumn('creator_earnings', 'title_snapshot')) {
                $table->string('title_snapshot')->nullable()->after('earnable_id');
            }
            if (! Schema::hasColumn('creator_earnings', 'qualified_watch_seconds')) {
                $table->unsignedBigInteger('qualified_watch_seconds')->nullable()->after('creator_share_bps');
            }
            if (! Schema::hasColumn('creator_earnings', 'metadata')) {
                $table->json('metadata')->nullable()->after('calculation_snapshot');
            }
        });
    }

    public function down(): void
    {
        Schema::table('creator_earnings', function (Blueprint $table): void {
            foreach (['earning_type', 'commissionable_amount_minor', 'title_snapshot', 'qualified_watch_seconds', 'metadata'] as $column) {
                if (Schema::hasColumn('creator_earnings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('creator_content_submissions', function (Blueprint $table): void {
            // These constraints deliberately use short explicit names because MySQL
            // limits identifier length. Drop by the same names on rollback.
            if (Schema::hasColumn('creator_content_submissions', 'creator_processing_addon_id')) {
                $table->dropForeign('ccs_processing_addon_fk');
                $table->dropColumn('creator_processing_addon_id');
            }
            if (Schema::hasColumn('creator_content_submissions', 'creator_processing_profile_id')) {
                $table->dropForeign('ccs_processing_profile_fk');
                $table->dropColumn('creator_processing_profile_id');
            }
        });

        Schema::dropIfExists('creator_commission_overrides');
        Schema::dropIfExists('creator_policy_violations');
        Schema::dropIfExists('creator_program_settings');
        Schema::dropIfExists('creator_assistance_requests');
        Schema::dropIfExists('creator_assistance_services');
        Schema::dropIfExists('creator_processing_addons');
        Schema::dropIfExists('creator_subscriptions');
        Schema::dropIfExists('creator_plans');
        Schema::dropIfExists('creator_processing_profiles');
    }
};
