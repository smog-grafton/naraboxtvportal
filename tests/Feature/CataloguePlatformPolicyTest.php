<?php

namespace Tests\Feature;

use App\Models\CatalogCollection;
use App\Models\CatalogPlatformPolicy;
use App\Models\Category;
use App\Models\Country;
use App\Models\Movie;
use App\Models\ProductionCompany;
use App\Models\TVShow;
use App\Models\User;
use App\Models\WatchHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CataloguePlatformPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.enabled' => false]);

        Country::query()->create(['code' => 'UG', 'name' => 'Uganda', 'region' => 'East Africa']);
        Country::query()->create(['code' => 'US', 'name' => 'United States', 'region' => 'North America']);
        CatalogPlatformPolicy::query()->create([
            'platform' => 'ios',
            'mode' => CatalogPlatformPolicy::MODE_RESTRICTED_LOCAL,
            'allowed_country_codes' => ['UG'],
            'requires_explicit_eligibility' => true,
        ]);
    }

    public function test_restricted_ios_receives_ugandan_titles_including_pending_reviews(): void
    {
        $eligible = Movie::factory()->create([
            'title' => 'Luganda Manual Film',
            'tmdb_id' => null,
            'metadata_source' => 'manual',
            'origin_country_code' => 'UG',
            'language' => 'Luganda',
            'original_language' => 'Luganda',
            'vj_id' => null,
            'ios_eligibility' => 'approved',
        ]);
        $localCategory = Category::query()->create(['name' => 'Ugandan Drama', 'slug' => 'ugandan-drama']);
        $eligible->update(['category_id' => $localCategory->id]);
        Movie::factory()->create(['title' => 'Ugandan Pending Film', 'category_id' => $localCategory->id, 'origin_country_code' => 'UG', 'ios_eligibility' => 'pending']);
        $foreign = Movie::factory()->create(['title' => 'Foreign Approved Film', 'origin_country_code' => 'US', 'ios_eligibility' => 'approved']);
        $foreignCategory = Category::query()->create(['name' => 'Foreign Drama', 'slug' => 'foreign-drama']);
        $foreign->update(['category_id' => $foreignCategory->id]);
        $localCollection = CatalogCollection::query()->create(['name' => 'Ugawood', 'slug' => 'ugawood', 'is_active' => true, 'platform_visibility' => ['ios']]);
        $foreignCollection = CatalogCollection::query()->create(['name' => 'Foreign Collection', 'slug' => 'foreign-collection', 'is_active' => true, 'platform_visibility' => ['ios']]);
        $eligible->catalogCollections()->attach($localCollection);
        $foreign->catalogCollections()->attach($foreignCollection);
        $eligibleShow = TVShow::factory()->create(['title' => 'Ugandan Manual Series', 'origin_country_code' => 'UG', 'ios_eligibility' => 'approved', 'tmdb_id' => null, 'metadata_source' => 'manual']);
        TVShow::factory()->create(['title' => 'Foreign Series', 'origin_country_code' => 'US', 'ios_eligibility' => 'approved']);

        $this->withHeader('X-NaraBox-Platform', 'ios')
            ->getJson('/api/v1/movies?sort=title&order=asc')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $eligible->id)
            ->assertJsonPath('data.0.metadata_source', 'manual')
            ->assertJsonPath('data.0.origin_country.code', 'UG')
            ->assertJsonPath('data.0.vj', null)
            ->assertJsonPath('data.0.language', 'Luganda')
            ->assertJsonPath('data.0.ios_eligible', true);

        $this->withHeader('X-NaraBox-Platform', 'ios')
            ->getJson('/api/v1/tv-shows?sort=title')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $eligibleShow->id);

        $this->withHeader('X-NaraBox-Platform', 'ios')
            ->getJson('/api/v1/search?q=Foreign')
            ->assertOk()
            ->assertJsonCount(0, 'data.archives');

        $this->withHeader('X-NaraBox-Platform', 'ios')
            ->getJson('/api/v1/categories')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'ugandan-drama');

        $this->withHeader('X-NaraBox-Platform', 'ios')
            ->getJson('/api/v1/catalog-collections')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'ugawood');

        $this->withHeader('X-NaraBox-Platform', 'ios')
            ->getJson('/api/v1/movies?collection=foreign-collection')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->withHeader('X-NaraBox-Platform', 'ios')
            ->getJson('/api/v1/movies/foreign-approved-film')
            ->assertNotFound();

        $this->withHeader('X-NaraBox-Platform', 'ios')
            ->getJson('/api/v1/player/foreign-approved-film?media_type=MOVIE')
            ->assertNotFound();

        $this->withHeader('X-NaraBox-Platform', 'ios')
            ->postJson('/api/v1/access/check', [
                'media_id' => $foreign->id,
                'media_type' => 'MOVIE',
            ])
            ->assertNotFound();

        $viewer = User::factory()->create();
        WatchHistory::query()->create([
            'user_id' => $viewer->id,
            'media_id' => $foreign->id,
            'media_type' => 'MOVIE',
            'progress_seconds' => 60,
            'total_seconds' => 120,
            'last_watched_at' => now(),
        ]);
        Sanctum::actingAs($viewer);

        $this->withHeader('X-NaraBox-Platform', 'ios')
            ->getJson('/api/v1/watch-history')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->withHeader('X-NaraBox-Platform', 'ios')
            ->postJson('/api/v1/watch-history', [
                'media_id' => $foreign->id,
                'media_type' => 'MOVIE',
                'progress_seconds' => 60,
            ])
            ->assertStatus(422);
    }

    public function test_android_and_web_keep_the_full_catalogue_and_ios_can_revert_to_full_mode(): void
    {
        $foreign = Movie::factory()->create(['title' => 'Foreign Catalogue Film', 'origin_country_code' => 'US', 'ios_eligibility' => 'ineligible']);

        $this->withHeader('X-NaraBox-Platform', 'android_mobile')
            ->getJson('/api/v1/movies?sort=title')
            ->assertOk()
            ->assertJsonPath('data.0.id', $foreign->id);

        CatalogPlatformPolicy::query()->where('platform', 'ios')->update(['mode' => CatalogPlatformPolicy::MODE_FULL, 'restrict_to_uganda' => false]);

        $this->withHeader('X-NaraBox-Platform', 'ios')
            ->getJson('/api/v1/movies?sort=title')
            ->assertOk()
            ->assertJsonPath('data.0.id', $foreign->id);
    }

    public function test_detail_payload_includes_production_company_metadata_without_requiring_tmdb(): void
    {
        $company = ProductionCompany::query()->create(['name' => 'Kampala Local Pictures', 'slug' => 'kampala-local-pictures', 'country_code' => 'UG']);
        $movie = Movie::factory()->create([
            'title' => 'Local Production',
            'tmdb_id' => null,
            'metadata_source' => 'manual',
            'origin_country_code' => 'UG',
            'ios_eligibility' => 'approved',
        ]);
        $movie->productionCompanies()->attach($company);

        $this->withHeader('X-NaraBox-Platform', 'ios')
            ->getJson('/api/v1/movies/'.$movie->slug)
            ->assertOk()
            ->assertJsonPath('metadata_source', 'manual')
            ->assertJsonPath('production_companies.0.name', 'Kampala Local Pictures');
    }
}
