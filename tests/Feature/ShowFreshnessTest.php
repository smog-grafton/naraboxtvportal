<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Season;
use App\Models\TVShow;
use App\Models\User;
use App\Models\VideoSource;
use App\Models\WatchHistory;
use App\Services\Catalog\ShowFreshness;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** "New Season 2" / "3 New Episodes" on show cards. Uses the dedicated test schema. */
class ShowFreshnessTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.enabled' => false]);
        $this->travelTo(now()->startOfMinute());
    }

    private function freshness(): ShowFreshness
    {
        $service = app(ShowFreshness::class);
        $service->flush();

        return $service;
    }

    private function episode(Season $season, int $number, int $daysAgo, bool $playable = true): Episode
    {
        $episode = $season->episodes()->create([
            'number' => $number,
            'title' => "Episode {$number}",
            'video_url' => $playable ? "https://cdn.example.test/{$season->id}-{$number}.mp4" : null,
            'is_active' => true,
            'publication_status' => 'published',
            'published_at' => now()->subDays($daysAgo),
        ]);
        $episode->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly();

        return $episode;
    }

    public function test_a_new_season_is_named_with_its_number(): void
    {
        $show = TVShow::factory()->create();
        $one = $show->seasons()->create(['number' => 1, 'title' => 'Season 1']);
        $two = $show->seasons()->create(['number' => 2, 'title' => 'Season 2']);
        foreach ([1, 2, 3] as $n) {
            $this->episode($one, $n, 90);
        }
        $this->episode($two, 1, 3);
        $this->episode($two, 2, 2);

        $fresh = $this->freshness()->for($show->id);

        $this->assertSame('new_season', $fresh['kind']);
        $this->assertSame('New Season 2', $fresh['label']);
        $this->assertSame(2, $fresh['season_number']);
        $this->assertSame(2, $fresh['new_episode_count']);
        $this->assertStringContainsString('Season 2', $fresh['detail']);
    }

    public function test_new_episodes_in_a_running_season_are_counted(): void
    {
        $show = TVShow::factory()->create();
        $season = $show->seasons()->create(['number' => 1, 'title' => 'Season 1']);
        $this->episode($season, 1, 60);
        $this->episode($season, 2, 5);
        $this->episode($season, 3, 4);
        $this->episode($season, 4, 1);

        $fresh = $this->freshness()->for($show->id);

        $this->assertSame('new_episodes', $fresh['kind']);
        $this->assertSame('3 New Episodes', $fresh['label']);
        $this->assertSame(['season' => 1, 'episode' => 4, 'title' => 'Episode 4'], $fresh['latest_episode']);
        $this->assertStringContainsString('S1:E4', $fresh['detail']);
    }

    public function test_coming_soon_placeholders_and_old_episodes_are_not_new(): void
    {
        $show = TVShow::factory()->create();
        $season = $show->seasons()->create(['number' => 1, 'title' => 'Season 1']);
        $this->episode($season, 1, 60);
        $this->episode($season, 2, 2, playable: false);

        $this->assertNull($this->freshness()->for($show->id));
        $this->assertNotContains($show->id, $this->freshness()->recentlyUpdatedIds());
    }

    public function test_an_episode_counts_from_when_its_source_arrived(): void
    {
        $show = TVShow::factory()->create();
        $season = $show->seasons()->create(['number' => 1, 'title' => 'Season 1']);
        $this->episode($season, 1, 80);
        $placeholder = $this->episode($season, 2, 70, playable: false);
        VideoSource::withoutEvents(function () use ($placeholder) {
            $source = $placeholder->videoSources()->create([
                'type' => 'url',
                'url' => 'https://cdn.example.test/late.mp4',
                'is_active' => true,
                'is_primary' => true,
            ]);
            $source->forceFill(['created_at' => now()->subDays(1)])->saveQuietly();
        });

        $fresh = $this->freshness()->for($show->id);

        $this->assertSame('new_episode', $fresh['kind']);
        $this->assertSame('New Episode', $fresh['label']);
    }

    public function test_a_series_whose_episodes_all_arrived_recently_is_new(): void
    {
        $show = TVShow::factory()->create();
        $season = $show->seasons()->create(['number' => 1, 'title' => 'Season 1']);
        $this->episode($season, 1, 6);
        $this->episode($season, 2, 6);

        $fresh = $this->freshness()->for($show->id);

        $this->assertSame('new_series', $fresh['kind']);
        $this->assertSame('New Series', $fresh['label']);
    }

    public function test_cards_everywhere_carry_freshness_and_the_tv_home_leads_with_updated_shows(): void
    {
        $user = User::factory()->create();
        $show = TVShow::factory()->create(['title' => 'Freshness Fixture Show', 'trending_score' => 999999]);
        $one = $show->seasons()->create(['number' => 1, 'title' => 'Season 1']);
        $two = $show->seasons()->create(['number' => 2, 'title' => 'Season 2']);
        $this->episode($one, 1, 90);
        $this->episode($two, 1, 1);
        WatchHistory::query()->create([
            'user_id' => $user->id,
            'media_id' => $show->id,
            'media_type' => 'TV_SHOW',
            'progress_seconds' => 100,
            'total_seconds' => 1000,
            'last_watched_at' => now()->subDays(20),
        ]);

        $list = $this->getJson('/api/v1/tv-shows?sort=recently_updated&per_page=50')->assertOk();
        $card = collect($list->json('data'))->firstWhere('id', $show->id);
        $this->assertSame('New Season 2', $card['freshness']['label']);

        $detail = $this->getJson("/api/v1/tv-shows/{$show->id}")->assertOk();
        $this->assertSame('new_season', $detail->json('data.freshness.kind') ?? $detail->json('freshness.kind'));

        $home = $this->actingAs($user, 'sanctum')->getJson('/api/v1/tv/home')->assertOk();
        $rails = collect($home->json('data.rails'));
        $yours = $rails->firstWhere('id', 'your-shows-updated');
        $this->assertNotNull($yours, 'shows the viewer follows that gained a season lead the home');
        $this->assertSame('New Season 2', collect($yours['items'])->firstWhere('entity_id', $show->id)['freshness']['label']);
        $this->assertNotNull($rails->firstWhere('id', 'new-episodes'));
    }
}
