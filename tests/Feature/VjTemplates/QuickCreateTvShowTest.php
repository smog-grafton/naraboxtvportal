<?php

namespace Tests\Feature\VjTemplates;

use App\Filament\Resources\SeasonResource\RelationManagers\EpisodesRelationManager;
use App\Filament\Resources\TVShowResource\Pages\CreateTVShow;
use App\Filament\Resources\TVShowResource\Pages\EditTVShow;
use App\Models\Category;
use App\Models\ContentEnrichment;
use App\Models\Episode;
use App\Models\Movie;
use App\Models\Season;
use App\Models\TVShow;
use App\Models\VideoSource;
use App\Models\VJ;
use App\Services\ContentCreation\LegacySeriesPlaceholder;
use App\Services\ContentCreation\TmdbSeasonImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class QuickCreateTvShowTest extends TestCase
{
    use QuickCreateFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTmdb();
        $this->fakeTeletyde();
    }

    public function test_tv_quick_create_stores_episode_defaults_marker_category_and_imports_seasons_in_background(): void
    {
        $this->signInAdmin();
        $category = $this->vjTranslated();
        $vj = $this->vjJunior();

        Livewire::test(CreateTVShow::class)
            ->set('data.template_key', 'std:'.$vj->id)
            ->set('data.tmdb_id', 1399)
            ->assertSet('data.title', 'Game of Thrones')
            ->call('create')
            ->assertHasNoFormErrors();

        $show = TVShow::query()->where('tmdb_id', 1399)->sole();
        $this->assertSame('Game of Thrones', $show->title);
        $this->assertSame($category->id, $show->category_id);
        $this->assertSame([$category->id], $show->categories()->pluck('categories.id')->all(), 'Marker kept once in the pivot.');
        $this->assertEquals(1200, $show->price_rent);
        $this->assertFalse((bool) $show->is_active);
        $this->assertSame('720p_compact', $show->source_defaults['processing_mode']);
        $this->assertSame(0, VideoSource::query()->count(), 'Show creation never creates a video.');

        $this->assertSame(ContentEnrichment::STATUS_COMPLETED, ContentEnrichment::query()->sole()->status);
        $this->assertSame([1, 2], $show->seasons()->orderBy('number')->pluck('number')->all(), 'Specials skipped.');
        $episodes = Episode::query()->whereIn('season_id', $show->seasons()->pluck('id'))->get();
        $this->assertCount(4, $episodes);
        $this->assertTrue($episodes->every(fn (Episode $episode): bool => ! $episode->is_active && $episode->publication_status === 'awaiting_source'));

        $placeholder = Movie::query()->where('media_type', 'SERIES')->sole();
        $this->assertSame($show->slug, $placeholder->slug, 'The legacy mirror resolves to the show by slug.');
        $this->assertSame($vj->id, $placeholder->vj_id);
    }

    public function test_repeated_season_import_fills_blanks_and_never_overwrites_episode_edits_or_media(): void
    {
        $vj = $this->vjJunior();
        $show = TVShow::factory()->create(['title' => 'Game of Thrones', 'tmdb_id' => 1399, 'vj_id' => $vj->id]);
        $importer = app(TmdbSeasonImporter::class);

        $first = $importer->import($show);
        $this->assertSame(4, $first['episodes_created']);

        $episode = Episode::query()->where('title', 'S1 Episode One')->sole();
        $episode->forceFill(['title' => 'Hand-edited title', 'video_url' => 'https://cdn.example.test/e1.mp4', 'is_active' => true])->save();

        $second = $importer->import($show->fresh());
        $this->assertSame(0, $second['episodes_created']);
        $this->assertSame(4, Episode::query()->count());
        $episode->refresh();
        $this->assertSame('Hand-edited title', $episode->title);
        $this->assertSame('https://cdn.example.test/e1.mp4', $episode->video_url);
        $this->assertTrue((bool) $episode->is_active);
        $this->assertSame(1, Movie::query()->where('media_type', 'SERIES')->count());
    }

    public function test_series_placeholder_is_resolved_by_show_linkage_and_vj_never_by_title_alone(): void
    {
        $junior = $this->vjJunior();
        $emmy = VJ::query()->create(['name' => 'VJ Emmy', 'slug' => 'vj-emmy']);
        $juniorShow = TVShow::factory()->create(['title' => 'Squid Game', 'vj_id' => $junior->id]);
        $emmyShow = TVShow::factory()->create(['title' => 'Squid Game', 'vj_id' => $emmy->id]);
        $resolver = app(LegacySeriesPlaceholder::class);

        $juniorMirror = $resolver->forShow($juniorShow);
        $emmyMirror = $resolver->forShow($emmyShow);

        $this->assertNotSame($juniorMirror->id, $emmyMirror->id);
        $this->assertSame($junior->id, $juniorMirror->vj_id);
        $this->assertSame($emmy->id, $emmyMirror->vj_id);
        $this->assertSame('squid-game', $juniorShow->slug);
        $this->assertSame('squid-game-vj-emmy', $emmyShow->slug);
        $this->assertSame($emmyShow->slug, $emmyMirror->slug);

        Season::query()->create(['tv_show_id' => $juniorShow->id, 'media_id' => $juniorMirror->id, 'number' => 1, 'title' => 'S1']);
        $this->assertSame($juniorMirror->id, $resolver->forShow($juniorShow)->id, 'Existing season linkage wins.');
        $this->assertSame(2, Movie::query()->where('media_type', 'SERIES')->count());
    }

    public function test_quick_add_video_source_on_an_episode_uses_the_show_defaults(): void
    {
        $this->signInAdmin();
        $vj = $this->vjJunior();
        $show = TVShow::factory()->create(['vj_id' => $vj->id, 'source_defaults' => [
            'type' => 'telescope', 'quality' => '1080p', 'format' => 'mp4', 'storage_target' => 'auto', 'processing_mode' => '1080p_balanced',
        ]]);
        $season = Season::query()->create(['tv_show_id' => $show->id, 'number' => 1, 'title' => 'Season 1']);
        $episode = Episode::query()->create(['season_id' => $season->id, 'number' => 3, 'title' => 'Third', 'is_active' => false, 'publication_status' => 'awaiting_source']);

        Livewire::test(EpisodesRelationManager::class, ['ownerRecord' => $season, 'pageClass' => \App\Filament\Resources\SeasonResource\Pages\EditSeason::class])
            ->mountTableAction('addVideoSource', $episode)
            ->assertTableActionDataSet(['type' => 'telescope', 'quality' => '1080p', 'processing_mode' => '1080p_balanced'])
            ->setTableActionData(['link' => 't.me/c/2489865945/77'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $source = VideoSource::query()->sole();
        $this->assertSame(Episode::class, $source->sourceable_type);
        $this->assertSame($episode->id, $source->sourceable_id);
        $this->assertSame('1080p', $source->quality);
        $this->assertSame('1080p_balanced', $source->metadata['processing']['mode']);
        $this->assertSame('https://t.me/c/2489865945/77', $source->metadata['telegram_url']);
        $this->assertNull($source->url);
    }

    public function test_tv_edit_season_import_uses_the_safe_importer(): void
    {
        $this->signInAdmin();
        $vj = $this->vjJunior();
        Category::query()->firstOrCreate(['slug' => 'vj-translated'], ['name' => 'VJ Translated']);
        $show = TVShow::factory()->create(['title' => 'Game of Thrones', 'tmdb_id' => 1399, 'vj_id' => $vj->id]);
        // A same-titled placeholder from another VJ must not be reused.
        $foreign = Movie::factory()->create(['title' => 'Game of Thrones', 'media_type' => 'SERIES', 'vj_id' => null]);

        Livewire::test(EditTVShow::class, ['record' => $show->getRouteKey()])
            ->callAction('import_seasons_episodes')
            ->assertNotified('Seasons & Episodes Imported');

        $this->assertSame(4, Episode::query()->count());
        $this->assertSame(0, Season::query()->where('media_id', $foreign->id)->count());
    }
}
