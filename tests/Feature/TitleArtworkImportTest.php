<?php

namespace Tests\Feature;

use App\Jobs\ImportTitleArtwork;
use App\Models\Movie;
use App\Models\Trailer;
use App\Models\TVShow;
use App\Services\Catalog\TitleArtworkImporter;
use App\Services\TmdbService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/** Logos, poster/backdrop copies and trailers for new, saved and existing titles. */
class TitleArtworkImportTest extends TestCase
{
    use DatabaseTransactions;

    private object $tmdb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmdb = new class extends TmdbService
        {
            public array $details = [];

            public array $downloads = [];

            public array $videos = [['id' => 'v1', 'key' => 'trailerKey1', 'name' => 'Official Trailer', 'site' => 'YouTube', 'type' => 'Trailer']];

            public function getMovieDetails(int $tmdbId): ?array
            {
                $this->details[] = "movie:{$tmdbId}";

                return ['id' => $tmdbId, 'title' => 'Fixture', 'poster_path' => '/poster.jpg', 'backdrop_path' => '/back.jpg',
                    'videos' => ['results' => $this->videos]];
            }

            public function getTvShowDetails(int $tmdbId): ?array
            {
                $this->details[] = "tv:{$tmdbId}";

                return ['id' => $tmdbId, 'name' => 'Fixture', 'poster_path' => '/poster.jpg', 'backdrop_path' => '/back.jpg',
                    'videos' => ['results' => $this->videos]];
            }

            public function findTitleLogoPath(string $kind, int $tmdbId): ?string
            {
                return '/logo.png';
            }

            public function downloadImage(string $imagePath, string $size = 'w500', string $type = 'poster'): ?string
            {
                $this->downloads[] = $type;

                return 'https://cdn.example.test/tmdb/'.$type.'s/'.basename(parse_url($imagePath, PHP_URL_PATH) ?: $imagePath);
            }
        };
        $this->app->instance(TmdbService::class, $this->tmdb);
    }

    public function test_a_bare_title_gets_its_logo_artwork_and_trailer(): void
    {
        $movie = Movie::factory()->create([
            'tmdb_id' => 9_100_001, 'logo' => null, 'thumbnail' => null,
            'backdrop' => 'https://image.tmdb.org/t/p/w1280/back.jpg',
        ]);

        $result = app(TitleArtworkImporter::class)->import($movie);
        $movie->refresh();

        $this->assertSame('stored', $result['logo']);
        $this->assertSame('https://cdn.example.test/tmdb/logos/logo.png', $movie->logo);
        $this->assertSame('https://cdn.example.test/tmdb/posters/poster.jpg', $movie->thumbnail);
        $this->assertSame('https://cdn.example.test/tmdb/backdrops/back.jpg', $movie->backdrop);
        $this->assertSame('added_1', $result['trailers']);
        $trailer = Trailer::query()->where('trailerable_type', $movie->getMorphClass())->where('trailerable_id', $movie->id)->sole();
        $this->assertSame('trailerKey1', $trailer->key);
        $this->assertTrue($trailer->is_primary);
        $this->assertFalse(TitleArtworkImporter::needsImport($movie));
    }

    public function test_staff_artwork_and_existing_trailers_are_kept_and_teasers_fill_in(): void
    {
        $kept = Movie::factory()->create([
            'tmdb_id' => 9_100_002, 'logo' => 'logos/staff.png', 'thumbnail' => 'posters/staff.jpg', 'backdrop' => 'backdrops/staff.jpg',
        ]);
        Trailer::query()->create(['trailerable_type' => $kept->getMorphClass(), 'trailerable_id' => $kept->id, 'key' => 'staffKey', 'name' => 'Staff trailer', 'site' => 'YouTube', 'type' => 'Trailer', 'is_primary' => true, 'is_active' => true]);

        $result = app(TitleArtworkImporter::class)->import($kept);
        $this->assertSame('kept', $result['logo']);
        $this->assertSame('kept', $result['trailers']);
        $this->assertSame('logos/staff.png', $kept->fresh()->logo);
        $this->assertSame([], $this->tmdb->downloads);
        $this->assertSame([], $this->tmdb->details, 'Nothing was missing, so TMDB was not asked.');

        // A show with only a teaser on TMDB still gets something to play.
        $this->tmdb->videos = [['id' => 'v2', 'key' => 'teaserKey', 'name' => 'Teaser', 'site' => 'YouTube', 'type' => 'Teaser']];
        $show = TVShow::factory()->create(['tmdb_id' => 9_100_003, 'logo' => 'logos/x.png', 'thumbnail' => 'p.jpg', 'backdrop' => 'b.jpg']);
        $this->assertSame('added_1', app(TitleArtworkImporter::class)->import($show)['trailers']);
        $this->assertSame('teaserKey', Trailer::query()->where('trailerable_id', $show->id)->where('trailerable_type', $show->getMorphClass())->value('key'));
    }

    public function test_new_and_retargeted_titles_schedule_the_import(): void
    {
        config(['services.tmdb.auto_import_artwork' => true]);
        Bus::fake([ImportTitleArtwork::class]);

        $movie = Movie::factory()->create(['tmdb_id' => 9_100_004, 'logo' => null]);
        Bus::assertDispatched(ImportTitleArtwork::class, fn ($job) => $job->kind === 'movie' && $job->titleId === $movie->id);

        Movie::factory()->create(['tmdb_id' => null, 'logo' => null]);
        Bus::assertDispatchedTimes(ImportTitleArtwork::class, 1);

        $movie->update(['tmdb_id' => 9_100_005]);
        Bus::assertDispatchedTimes(ImportTitleArtwork::class, 2);

        $movie->update(['title' => 'Renamed']);
        Bus::assertDispatchedTimes(ImportTitleArtwork::class, 2);
    }

    public function test_the_terminal_command_fills_missing_titles(): void
    {
        $movie = Movie::factory()->create(['tmdb_id' => 9_100_006, 'logo' => null, 'thumbnail' => 'p.jpg', 'backdrop' => 'b.jpg']);

        $this->artisan('catalog:import-artwork', ['--type' => 'movies', '--ids' => (string) $movie->id, '--dry-run' => true, '--sleep' => 0])
            ->assertSuccessful();
        $this->assertNull($movie->fresh()->logo);

        $this->artisan('catalog:import-artwork', ['--type' => 'movies', '--ids' => (string) $movie->id, '--sleep' => 0])
            ->expectsOutputToContain('Logos stored: 1')
            ->assertSuccessful();
        $this->assertSame('https://cdn.example.test/tmdb/logos/logo.png', $movie->fresh()->logo);
        $this->assertTrue(TitleArtworkImporter::missingQuery(Movie::class)->whereKey($movie->id)->doesntExist());
    }

    public function test_admin_buttons_are_on_the_list_and_edit_pages_and_import(): void
    {
        $role = \App\Models\Role::query()->firstOrCreate(['name' => 'admin'], ['display_name' => 'Administrator']);
        $this->actingAs(\App\Models\User::factory()->create(['role_id' => $role->id]));
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        $movie = Movie::factory()->create(['tmdb_id' => 9_100_007, 'logo' => null, 'thumbnail' => 'p.jpg', 'backdrop' => 'b.jpg']);

        \Livewire\Livewire::test(\App\Filament\Resources\MovieResource\Pages\ListMovies::class)
            ->assertActionVisible('sync_logos')
            ->assertTableBulkActionExists('import_logos');

        \Livewire\Livewire::test(\App\Filament\Resources\MovieResource\Pages\EditMovie::class, ['record' => $movie->getRouteKey()])
            ->assertActionVisible('import_artwork')
            ->callAction('import_artwork')
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame('https://cdn.example.test/tmdb/logos/logo.png', $movie->fresh()->logo);
        $this->assertTrue(TitleArtworkImporter::hasTrailer($movie));
    }
}
