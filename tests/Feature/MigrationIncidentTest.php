<?php

namespace Tests\Feature;

use App\Filament\Resources\MovieResource\Pages\EditMovie;
use App\Models\CatalogPlatformPolicy;
use App\Models\Movie;
use App\Models\Role;
use App\Models\TVShow;
use App\Models\User;
use App\Services\Storage\LaravelAssetUrlResolver;
use App\Services\Storage\StorageTargetRegistry;
use App\Services\TmdbService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MigrationIncidentTest extends TestCase
{
    use RefreshDatabase;

    private function artworkStorage(): string
    {
        Storage::fake('legacy_public');
        Storage::fake('incident_artwork');
        config([
            'api.enabled' => false,
            'storage_migration.default_public_target_key' => 'incident_artwork',
            'storage_targets.targets.incident_artwork' => [
                'disk' => 'incident_artwork', 'enabled' => true, 'writable' => true,
                'provider' => 's3_compatible', 'public_url' => 'https://artwork.example.test',
            ],
        ]);
        $this->app->forgetInstance(StorageTargetRegistry::class);

        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLkzgAAAABJRU5ErkJggg==');
    }

    public static function imports(): array
    {
        return [
            'movie poster full URL' => [Movie::class, 'thumbnail', 'poster', 'w500', 'https://image.tmdb.org/t/p/w500/art.png'],
            'movie backdrop parsed path' => [Movie::class, 'backdrop', 'backdrop', 'w1280', '/t/p/w1280/art.png'],
            'show poster bare path' => [TVShow::class, 'thumbnail', 'poster', 'w500', '/art.png'],
            'show backdrop full URL' => [TVShow::class, 'backdrop', 'backdrop', 'w1280', 'https://image.tmdb.org/t/p/w1280/art.png'],
        ];
    }

    #[DataProvider('imports')]
    public function test_tmdb_artwork_writes_to_target_and_survives_api_resolution(string $model, string $field, string $type, string $size, string $input): void
    {
        $png = $this->artworkStorage();
        Http::preventStrayRequests();
        Http::fake(['https://image.tmdb.org/t/p/'.$size.'/art.png' => Http::response($png, 200)]);
        $url = app(TmdbService::class)->downloadImage($input, $size, $type);
        $path = 'tmdb/'.$type.'s/tmdb_'.md5('/art.png'.$size).'.png';
        $this->assertSame('https://artwork.example.test/'.$path, $url);
        Storage::disk('incident_artwork')->assertExists($path);
        Storage::disk('legacy_public')->assertMissing($path);
        $item = $model::factory()->create([$field => $url]);
        $this->getJson('/api/v1/'.($model === Movie::class ? 'movies/' : 'tv-shows/').$item->id)
            ->assertOk()->assertJsonPath($field, $url);
    }

    public function test_legacy_variants_and_absolute_object_urls_resolve_without_double_storage(): void
    {
        $png = $this->artworkStorage();
        $resolver = app(LaravelAssetUrlResolver::class);
        foreach (['posters/p.png', 'backdrops/b.png'] as $path) {
            Storage::disk('legacy_public')->put($path, $png);
            $expected = url(Storage::disk('legacy_public')->url($path));
            foreach ([$path, 'storage/'.$path, '/storage/'.$path] as $value) $this->assertSame($expected, $resolver->publicUrl($value));
        }
        foreach (['https://artwork.example.test/poster.jpg', 'https://image.tmdb.org/t/p/w500/p.jpg', 'https://portal.naraboxtv.com/storage/actors/a.jpg'] as $url) $this->assertSame($url, $resolver->publicUrl($url));
        Http::assertNothingSent();
    }

    public function test_filament_preserves_legacy_and_absolute_artwork_and_serves_same_origin_previews(): void
    {
        Queue::fake();
        $png = $this->artworkStorage();
        $role = Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Administrator', 'description' => 'Administrator']);
        $admin = User::factory()->create(['role_id' => $role->id]);
        $this->actingAs($admin);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        Storage::disk('legacy_public')->put('thumbnails/old.png', $png);
        Storage::disk('incident_artwork')->put('backdrops/new.png', $png);
        $movie = Movie::factory()->create(['thumbnail' => 'thumbnails/old.png', 'backdrop' => 'https://artwork.example.test/backdrops/new.png']);
        $component = Livewire::test(EditMovie::class, ['record' => $movie->getRouteKey()]);
        $this->assertContains($movie->thumbnail, array_values($component->get('data.thumbnail')));
        $this->assertContains($movie->backdrop, array_values($component->get('data.backdrop')));
        foreach ([$movie->thumbnail, $movie->backdrop] as $value) {
            $this->get(URL::temporarySignedRoute('admin.media-preview', now()->addMinute(), compact('value')))
                ->assertOk()->assertHeader('Content-Type', 'image/png')->assertContent($png);
        }
        $component->fillForm(['thumbnail_url' => 'https://image.tmdb.org/t/p/w500/replacement.jpg'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('https://image.tmdb.org/t/p/w500/replacement.jpg', $movie->fresh()->thumbnail);
        $this->assertSame($movie->backdrop, $movie->fresh()->backdrop);
        $this->get(URL::temporarySignedRoute('admin.media-preview', now()->addMinute(), ['value' => 'http://127.0.0.1/private']))->assertNotFound();
    }

    public function test_uganda_policy_covers_legacy_country_pending_reviews_caches_and_details(): void
    {
        config(['api.enabled' => false]);
        CatalogPlatformPolicy::create(['platform' => 'ios', 'mode' => 'full', 'requires_explicit_eligibility' => true, 'allowed_country_codes' => ['US']]);
        $local = Movie::factory()->create(['title' => 'Uganda Incident Film', 'origin_country_code' => null, 'country' => 'Uganda', 'ios_eligibility' => 'pending', 'is_premium' => true]);
        $foreign = Movie::factory()->create(['title' => 'Foreign Incident Film', 'origin_country_code' => null, 'country' => 'United States', 'ios_eligibility' => 'pending', 'is_premium' => true]);
        $show = TVShow::factory()->create(['title' => 'Foreign Incident Series', 'origin_country_code' => null, 'country' => 'KR', 'ios_eligibility' => 'pending']);
        TVShow::factory()->create(['title' => 'Uganda Incident Series', 'origin_country_code' => null, 'country' => 'UGA', 'ios_eligibility' => 'pending']);

        foreach (['android_mobile', 'android_tv', 'web'] as $platform) {
            $this->withHeader('X-NaraBox-Platform', $platform)->getJson('/api/v1/movies')->assertOk()->assertSee('Foreign Incident Film');
            $this->getJson('/api/v1/trending?type=movie')->assertOk();
        }
        foreach (['/movies', '/movies?filter=premium', '/tv-shows', '/search?q=Incident', '/trending?type=movie', '/movies/'.$local->id.'/similar', '/hero', '/movies/selected-today', '/catalog-collections', '/categories', '/genres'] as $endpoint) {
            $this->withHeader('X-NaraBox-Platform', 'ios')->getJson('/api/v1'.$endpoint)
                ->assertOk()->assertDontSee('Foreign Incident');
        }
        $this->getJson('/api/v1/movies/'.$local->id)->assertOk()->assertJsonPath('title', $local->title);
        $this->getJson('/api/v1/movies/'.$foreign->id)->assertNotFound();
        $this->getJson('/api/v1/tv-shows/'.$show->id)->assertNotFound();
        $this->getJson('/api/v1/bootstrap?platform=ios')->assertOk()->assertJsonPath('data.catalog_policy.restricted', true);
    }
}
