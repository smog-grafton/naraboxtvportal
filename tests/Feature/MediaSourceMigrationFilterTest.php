<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\TVShow;
use App\Models\VideoSource;
use App\Services\MediaSourceMigrationFilterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MediaSourceMigrationFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_movie_filter_distinguishes_legacy_only_and_migrated_sources(): void
    {
        $legacyOnly = Movie::factory()->create([
            'video_url' => 'https://cdn.naraboxtv.com/media/legacy-only.mp4',
        ]);
        $migrated = Movie::factory()->create([
            'video_url' => 'https://cdn.naraboxtv.com/media/migrated.mp4',
        ]);
        $objectOnly = Movie::factory()->create(['video_url' => null]);

        $this->videoSource($migrated, 'https://nbxgen.naraboxtv.com/videos/migrated.mp4');
        $this->videoSource($objectOnly, 'https://usc1.contabostorage.com/tenant:nbx/videos/object.mp4');

        $service = app(MediaSourceMigrationFilterService::class);

        $this->assertSame(
            [$legacyOnly->id],
            $service->applyToMovieOrEpisode(Movie::query(), 'legacy_without_object')->pluck('id')->all(),
        );
        $this->assertEqualsCanonicalizing(
            [$legacyOnly->id, $migrated->id],
            $service->applyToMovieOrEpisode(Movie::query(), 'legacy_present')->pluck('id')->all(),
        );
        $this->assertEqualsCanonicalizing(
            [$migrated->id, $objectOnly->id],
            $service->applyToMovieOrEpisode(Movie::query(), 'object_present')->pluck('id')->all(),
        );
    }

    public function test_tv_show_filter_includes_sources_on_nested_episodes(): void
    {
        $legacyShow = TVShow::factory()->create();
        $season = $legacyShow->seasons()->create([
            'media_id' => Movie::factory()->create()->id,
            'number' => 1,
            'title' => 'Season 1',
        ]);
        $season->episodes()->create([
            'number' => 1,
            'title' => 'Legacy episode',
            'video_url' => 'https://cdn.naraboxtv.com/shows/legacy.mp4',
        ]);

        $objectShow = TVShow::factory()->create();
        $objectSeason = $objectShow->seasons()->create([
            'media_id' => Movie::factory()->create()->id,
            'number' => 1,
            'title' => 'Season 1',
        ]);
        $episode = $objectSeason->episodes()->create(['number' => 1, 'title' => 'Object episode']);
        $this->videoSource($episode, 'https://nbxgen.naraboxtv.com/videos/episode.mp4');

        $service = app(MediaSourceMigrationFilterService::class);

        $this->assertSame(
            [$legacyShow->id],
            $service->applyToTvShow(TVShow::query(), 'legacy_present')->pluck('id')->all(),
        );
        $this->assertSame(
            [$objectShow->id],
            $service->applyToTvShow(TVShow::query(), 'object_present')->pluck('id')->all(),
        );
    }

    private function videoSource(object $sourceable, string $url): void
    {
        VideoSource::withoutEvents(fn () => VideoSource::query()->create([
            'sourceable_type' => $sourceable->getMorphClass(),
            'sourceable_id' => $sourceable->getKey(),
            'type' => 'contabo_object_storage',
            'url' => $url,
            'quality' => '720p',
            'format' => 'mp4',
            'is_primary' => true,
            'is_active' => true,
            'storage_object_key' => 'videos/'.basename($url),
            'storage_target_key' => str_contains($url, 'nbxgen.') ? 'r2_nbx' : 'contabo_nbx',
        ]));
    }
}
