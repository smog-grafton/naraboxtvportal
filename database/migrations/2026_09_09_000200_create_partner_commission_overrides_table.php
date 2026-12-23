<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_commission_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('percentage_bps');
            $table->string('transaction_type', 24)->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('status', 24)->default('active');
            $table->text('reason');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(
                ['partner_id', 'status', 'starts_at', 'ends_at'],
                'partner_commission_override_active_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_commission_overrides');
    }
};
