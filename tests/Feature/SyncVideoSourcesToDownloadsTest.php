<?php

namespace Tests\Feature;

use App\Models\DownloadSource;
use App\Models\Movie;
use App\Models\VideoSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SyncVideoSourcesToDownloadsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_copies_and_backfills_the_storage_target_key(): void
    {
        $movie = Movie::factory()->create(['download_enabled' => true]);
        $source = VideoSource::withoutEvents(fn () => VideoSource::query()->create([
            'sourceable_type' => Movie::class,
            'sourceable_id' => $movie->id,
            'type' => 'contabo_object_storage',
            'url' => 'https://usc1.contabostorage.com/tenant:nb-nbx/videos/movie.mp4',
            'quality' => '720p',
            'format' => 'mp4',
            'is_active' => true,
            'storage_target_key' => 'contabo_nb_nbx',
        ]));

        $this->artisan('videos:sync-downloads')->assertExitCode(0);

        $download = DownloadSource::query()->sole();
        $this->assertSame('contabo_nb_nbx', $download->storage_target_key);

        $download->update(['storage_target_key' => null]);
        $this->artisan('videos:sync-downloads')->assertExitCode(0);

        $this->assertSame('contabo_nb_nbx', $download->fresh()->storage_target_key);
        $this->assertSame($source->url, $download->fresh()->url);
    }
}
