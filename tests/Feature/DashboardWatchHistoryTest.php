<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\TVShow;
use App\Models\User;
use App\Models\VJ;
use App\Models\WatchHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DashboardWatchHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_series_in_the_history_is_reported_as_a_series_with_its_episode(): void
    {
        config(['api.enabled' => false]);
        $viewer = User::factory()->create();
        $vj = VJ::factory()->create(['name' => 'VJ Junior']);
        $show = TVShow::factory()->create(['title' => 'Silo', 'vj_id' => $vj->id, 'logo' => '/silo.png']);
        $episode = $show->seasons()->create(['number' => 3])->episodes()->create(['number' => 10, 'title' => 'The Finale']);
        $movie = Movie::factory()->create(['title' => 'Nocturne']);
        WatchHistory::create(['user_id' => $viewer->id, 'media_id' => $show->id, 'media_type' => 'TV_SHOW', 'episode_id' => $episode->id, 'progress_seconds' => 600, 'total_seconds' => 3000, 'last_watched_at' => now()]);
        WatchHistory::create(['user_id' => $viewer->id, 'media_id' => $movie->id, 'media_type' => 'MOVIE', 'progress_seconds' => 60, 'total_seconds' => 6000, 'last_watched_at' => now()->subHour()]);
        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('vault.watchHistory.0.media_type', 'TV_SHOW')
            ->assertJsonPath('vault.watchHistory.0.title', 'Silo')
            ->assertJsonPath('vault.watchHistory.0.vj', 'VJ Junior')
            ->assertJsonPath('vault.watchHistory.0.slug', $show->slug)
            ->assertJsonPath('vault.watchHistory.0.logo', 'https://image.tmdb.org/t/p/w500/silo.png')
            ->assertJsonPath('vault.watchHistory.0.episode.season_number', 3)
            ->assertJsonPath('vault.watchHistory.0.episode.episode_number', 10)
            ->assertJsonPath('vault.watchHistory.0.episode.title', 'The Finale')
            ->assertJsonPath('vault.watchHistory.1.media_type', 'MOVIE')
            ->assertJsonPath('vault.watchHistory.1.episode', null);
    }
}
