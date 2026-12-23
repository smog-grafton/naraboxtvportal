<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('countries', function (Blueprint $table): void {
            $table->id();
            $table->char('code', 2)->unique();
            $table->string('name');
            $table->string('region')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('production_companies', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('slug')->unique();
            $table->string('country_code', 2)->nullable()->index();
            $table->string('logo')->nullable();
            $table->text('description')->nullable();
            $table->string('contact_email')->nullable();
            $table->string('website')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('catalog_collections', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->string('image')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->json('platform_visibility')->nullable();
            $table->timestamps();
        });

        Schema::create('catalog_collectionables', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('catalog_collection_id')->constrained()->cascadeOnDelete();
            $table->morphs('collectable');
            $table->timestamps();
            $table->unique(['catalog_collection_id', 'collectable_type', 'collectable_id'], 'catalog_collectionable_unique');
        });

        Schema::create('production_companyables', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('production_company_id')->constrained()->cascadeOnDelete();
            $table->morphs('content');
            $table->timestamps();
            $table->unique(['production_company_id', 'content_type', 'content_id'], 'production_companyable_unique');
        });

        Schema::create('catalog_platform_policies', function (Blueprint $table): void {
            $table->id();
            $table->string('platform')->unique();
            $table->string('mode')->default('full');
            $table->json('allowed_country_codes')->nullable();
            $table->boolean('requires_explicit_eligibility')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        foreach (['movies', 'tv_shows'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $table->string('metadata_source', 20)->default('tmdb')->index();
                $table->string('origin_country_code', 2)->nullable()->index();
                $table->json('production_country_codes')->nullable();
                $table->string('ios_eligibility', 20)->default('pending')->index();
                $table->index(['origin_country_code', 'ios_eligibility'], $tableName.'_ios_catalogue_index');
            });
        }

        // This is deterministic provenance, not an origin-country guess: a
        // title without a TMDB identifier is an existing manual record.
        foreach (['movies', 'tv_shows'] as $tableName) {
            DB::table($tableName)->whereNull('tmdb_id')->update(['metadata_source' => 'manual']);
        }
    }

    public function down(): void
    {
        foreach (['movies', 'tv_shows'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $table->dropIndex($tableName.'_ios_catalogue_index');
                $table->dropColumn(['metadata_source', 'origin_country_code', 'production_country_codes', 'ios_eligibility']);
            });
        }

        Schema::dropIfExists('catalog_platform_policies');
        Schema::dropIfExists('production_companyables');
        Schema::dropIfExists('catalog_collectionables');
        Schema::dropIfExists('catalog_collections');
        Schema::dropIfExists('production_companies');
        Schema::dropIfExists('countries');
    }
};
