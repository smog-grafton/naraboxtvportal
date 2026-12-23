<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\TVShow;
use App\Services\Catalog\TitleLogoImporter;
use App\Services\TmdbService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** Title logos are copied into catalogue storage, fill-only. Uses the existing test schema. */
class TitleLogoImporterTest extends TestCase
{
    use DatabaseTransactions;

    private object $tmdb;

    protected function setUp(): void
    {
        parent::setUp();
        // TMDB and storage stand-ins: lookups by TMDB id, downloads to "stored/<type>/<file>".
        $this->tmdb = new class extends TmdbService
        {
            public array $lookups = [];

            public array $downloads = [];

            public ?string $logoPath = '/abc123.png';

            public bool $downloadFails = false;

            public function findTitleLogoPath(string $kind, int $tmdbId): ?string
            {
                $this->lookups[] = "{$kind}:{$tmdbId}";

                return $this->logoPath;
            }

            public function downloadImage(string $imagePath, string $size = 'w500', string $type = 'poster'): ?string
            {
                $this->downloads[] = [$imagePath, $size, $type];

                return $this->downloadFails ? null : 'https://cdn.example.test/tmdb/'.$type.'s/'.basename($imagePath);
            }
        };
        $this->app->instance(TmdbService::class, $this->tmdb);
    }

    public function test_a_missing_logo_is_imported_into_catalogue_storage(): void
    {
        $movie = Movie::factory()->create(['tmdb_id' => 603, 'logo' => null]);
        $show = TVShow::factory()->create(['tmdb_id' => 1399, 'logo' => null]);
        $importer = app(TitleLogoImporter::class);

        $this->assertSame(TitleLogoImporter::STORED, $importer->import($movie)['status']);
        $this->assertSame(TitleLogoImporter::STORED, $importer->import($show)['status']);

        $this->assertSame('https://cdn.example.test/tmdb/logos/abc123.png', $movie->fresh()->logo);
        $this->assertSame(['movie:603', 'tv:1399'], $this->tmdb->lookups);
        $this->assertSame(['/abc123.png', 'w500', 'logo'], $this->tmdb->downloads[0]);
    }

    public function test_staff_logos_are_kept_and_tmdb_hosted_logos_are_copied(): void
    {
        $staff = Movie::factory()->create(['tmdb_id' => 11, 'logo' => 'logos/staff-upload.png']);
        $remote = Movie::factory()->create(['tmdb_id' => 12, 'logo' => 'https://image.tmdb.org/t/p/w500/remote.png']);
        $importer = app(TitleLogoImporter::class);

        $this->assertSame(TitleLogoImporter::KEPT, $importer->import($staff)['status']);
        $this->assertSame('logos/staff-upload.png', $staff->fresh()->logo);

        $this->assertSame(TitleLogoImporter::STORED, $importer->import($remote)['status']);
        $this->assertSame('https://cdn.example.test/tmdb/logos/remote.png', $remote->fresh()->logo);
        $this->assertSame([], $this->tmdb->lookups, 'Neither title needed a TMDB lookup.');

        // Replace on request (the Filament "Replace logo from TMDB" action).
        $this->assertSame(TitleLogoImporter::STORED, $importer->import($staff, replace: true)['status']);
        $this->assertSame('https://cdn.example.test/tmdb/logos/abc123.png', $staff->fresh()->logo);
    }

    public function test_titles_without_tmdb_or_a_logo_report_why(): void
    {
        $importer = app(TitleLogoImporter::class);
        $this->assertSame(TitleLogoImporter::NO_TMDB_ID, $importer->import(Movie::factory()->create(['tmdb_id' => null, 'logo' => null]))['status']);

        $this->tmdb->logoPath = null;
        $this->assertSame(TitleLogoImporter::NOT_FOUND, $importer->import(Movie::factory()->create(['tmdb_id' => 77, 'logo' => null]))['status']);

        $this->tmdb->logoPath = '/x.png';
        $this->tmdb->downloadFails = true;
        $movie = Movie::factory()->create(['tmdb_id' => 78, 'logo' => null]);
        $this->assertSame(TitleLogoImporter::FAILED, $importer->import($movie)['status']);
        $this->assertNull($movie->fresh()->logo);
    }

    public function test_the_backfill_command_reports_what_it_stored(): void
    {
        Movie::factory()->create(['tmdb_id' => 9001, 'logo' => null, 'views_count' => 999999999]);

        $this->artisan('catalog:sync-logos', ['--type' => 'movies', '--limit' => 1, '--sleep' => 0])
            ->expectsOutputToContain('Logos stored: 1')
            ->assertSuccessful();
    }
}
