<?php

namespace Tests\Feature\VjTemplates;

use App\Filament\Resources\MovieResource\Pages\CreateMovie;
use App\Jobs\DispatchVideoSourceImport;
use App\Jobs\EnrichTitleFromTmdb;
use App\Models\Actor;
use App\Models\ContentEnrichment;
use App\Models\Movie;
use App\Models\Role;
use App\Models\User;
use App\Models\VideoSource;
use App\Models\VJ;
use App\Services\ContentCreation\ContentTemplateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class QuickCreateMovieTest extends TestCase
{
    use QuickCreateFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTmdb();
        $this->fakeTeletyde();
    }

    public function test_vj_junior_standard_tmdb_and_telegram_link_creates_a_ready_to_import_movie(): void
    {
        $this->signInAdmin();
        $category = $this->vjTranslated();
        $vj = $this->vjJunior();
        // A legacy actor imported earlier by name only is reused, not duplicated.
        $norton = Actor::query()->create(['name' => 'Edward Norton', 'image' => '/norton.jpg']);

        Livewire::test(CreateMovie::class)
            ->set('data.template_key', 'std:'.$vj->id)
            ->set('data.tmdb_search', 'Fight Club')
            ->set('data.tmdb_selected_result', 550)
            ->set('data.first_source.link', 'https://t.me/c/2489865945/45')
            ->call('create')
            ->assertHasNoFormErrors();

        $movie = Movie::query()->where('tmdb_id', 550)->sole();
        $this->assertSame('Fight Club', $movie->title, 'Title comes exactly from TMDB, no VJ suffix.');
        $this->assertSame('fight-club-vj-junior', $movie->slug);
        $this->assertSame($vj->id, $movie->vj_id);
        $this->assertSame($category->id, $movie->category_id);
        $this->assertFalse((bool) $movie->is_free);
        $this->assertTrue((bool) $movie->is_premium);
        $this->assertEquals(1200, $movie->price_rent);
        $this->assertEquals(3200, $movie->price_buy);
        $this->assertTrue((bool) $movie->is_featured);
        $this->assertTrue((bool) $movie->download_enabled);
        $this->assertSame('tmdb', $movie->metadata_source);
        $this->assertSame('1999-10-15', $movie->release_date->format('Y-m-d'));
        $this->assertFalse((bool) $movie->is_active, 'Not public until the source is playable.');
        $this->assertSame('awaiting_source', $movie->publication_status);
        $this->assertNull($movie->content_template_id, 'Computed Standard has no stored row.');
        $this->assertSame([
            'type' => 'telescope', 'quality' => '720p', 'format' => 'mp4', 'storage_target' => 'auto', 'processing_mode' => '720p_compact',
        ], $movie->source_defaults);
        $this->assertEqualsCanonicalizing(['Drama', 'Thriller'], $movie->genres()->pluck('name')->all());

        // Cast reused by TMDB person ID with roles and billing order.
        $cast = $movie->actors()->orderByPivot('order')->get();
        $this->assertSame(['Edward Norton', 'Brad Pitt'], $cast->pluck('name')->all());
        $this->assertSame($norton->id, $cast[0]->id);
        $this->assertSame(819, $norton->fresh()->tmdb_person_id);
        $this->assertSame('Narrator', $cast[0]->pivot->role);
        $this->assertSame(1, (int) $cast[1]->pivot->order);

        $source = VideoSource::query()->where('sourceable_type', Movie::class)->where('sourceable_id', $movie->id)->sole();
        $this->assertSame('telescope', $source->type);
        $this->assertNull($source->url, 'A Telegram link is never stored as a playable URL.');
        $this->assertSame('https://t.me/c/2489865945/45', $source->metadata['telegram_url']);
        $this->assertSame('720p', $source->quality);
        $this->assertSame('mp4', $source->format);
        $this->assertNull($source->file_size);
        $this->assertNull($source->duration_seconds);
        $this->assertFalse((bool) $source->is_active);
        $this->assertSame('dispatched', $source->metadata['dispatch']['status']);
        $this->assertNotEmpty($source->processing_job_id);
        $this->assertSame('title_create', $source->metadata['created_via']);

        Http::assertSentCount(1 + $this->tmdbAndImageRequests());
        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://teletyde.example/api/worker/telescope/jobs') {
                return false;
            }
            $payload = $request->data();

            return $payload['link'] === 'https://t.me/c/2489865945/45'
                && $payload['storage_target'] === 'auto'
                && $payload['processing']['mode'] === '720p_compact'
                && (int) $payload['processing']['rf'] === 26
                && $payload['processing']['ignore_dimensions'] === false;
        });

        // Background enrichment ran after commit (sync queue in tests).
        $enrichment = ContentEnrichment::query()->sole();
        $this->assertSame(ContentEnrichment::STATUS_COMPLETED, $enrichment->status);
        $this->assertSame(1, $movie->crew()->where('name', 'David Fincher')->count());
        $this->assertSame(1, $movie->trailers()->count());
        $this->assertSame('tt0137523', $movie->fresh()->imdb_id);
    }

    public function test_create_reserves_the_source_without_network_work_and_queues_the_rest(): void
    {
        $this->signInAdmin();
        $this->vjTranslated();
        $vj = $this->vjJunior();
        Queue::fake();

        $page = Livewire::test(CreateMovie::class)
            ->set('data.template_key', 'std:'.$vj->id)
            ->set('data.tmdb_id', 550)
            ->set('data.first_source.link', 'https://t.me/c/2489865945/45');
        $requestsBefore = count(Http::recorded());

        $started = hrtime(true);
        $page->call('create')->assertHasNoFormErrors();
        $elapsedMs = (hrtime(true) - $started) / 1e6;

        $this->assertSame($requestsBefore, count(Http::recorded()), 'No TMDB or Teletyde call happens inside the Create click.');
        $source = VideoSource::query()->sole();
        $this->assertSame('pending', $source->metadata['dispatch']['status']);
        $this->assertSame('submitting', $source->metadata['telescope_status']);
        Queue::assertPushed(DispatchVideoSourceImport::class, fn ($job) => $job->videoSourceId === $source->id);
        Queue::assertPushed(EnrichTitleFromTmdb::class, 1);

        fwrite(STDERR, sprintf("\n[measure] Create click → movie + pending Telescope source committed: %.0f ms (Livewire test harness, local MySQL)\n", $elapsedMs));
    }

    public function test_free_template_applies_free_access_without_prices(): void
    {
        $admin = $this->signInAdmin();
        $this->vjTranslated();
        $vj = $this->vjJunior();
        $free = app(ContentTemplateService::class)->save([
            'vj_id' => $vj->id, 'name' => 'Free', 'scope' => 'both', 'settings' => ['is_free' => true, 'is_featured' => false],
        ], $admin);

        Livewire::test(CreateMovie::class)
            ->set('data.template_key', 'tpl:'.$free->id)
            ->assertSet('data.vj_id', $vj->id)
            ->assertSet('data.is_free', true)
            ->assertSet('data.is_premium', false)
            ->assertSet('data.price_rent', null)
            ->set('data.tmdb_id', 550)
            ->call('create')
            ->assertHasNoFormErrors();

        $movie = Movie::query()->where('tmdb_id', 550)->sole();
        $this->assertTrue((bool) $movie->is_free);
        $this->assertFalse((bool) $movie->is_premium);
        $this->assertNull($movie->price_rent);
        $this->assertNull($movie->price_buy);
        $this->assertFalse((bool) $movie->is_featured);
        $this->assertSame($free->id, $movie->content_template_id);
        $this->assertSame(0, VideoSource::query()->count(), 'A blank link creates only the title.');
    }

    public function test_special_template_prices_and_server_side_enforcement(): void
    {
        $admin = $this->signInAdmin();
        $this->vjTranslated();
        $vj = $this->vjJunior();
        $special = app(ContentTemplateService::class)->save([
            'vj_id' => $vj->id, 'name' => 'Special', 'scope' => 'movie', 'settings' => ['price_rent' => 2500, 'price_buy' => 6000],
        ], $admin);

        Livewire::test(CreateMovie::class)
            ->set('data.template_key', 'tpl:'.$special->id)
            ->set('data.tmdb_id', 550)
            // Tampered state: both free and premium. The server keeps it paid.
            ->set('data.is_free', true)
            ->set('data.is_premium', true)
            ->call('create')
            ->assertHasNoFormErrors();

        $movie = Movie::query()->where('tmdb_id', 550)->sole();
        $this->assertFalse((bool) $movie->is_free);
        $this->assertTrue((bool) $movie->is_premium);
    }

    public function test_manual_movie_without_tmdb_still_gets_new_form_defaults(): void
    {
        $this->signInAdmin();
        $category = $this->vjTranslated();

        Livewire::test(CreateMovie::class)
            ->assertSet('data.category_id', $category->id)
            ->assertSet('data.price_rent', '1200')
            ->assertSet('data.send_push_on_save', false)
            ->assertSet('data.first_source.type', 'telescope')
            ->assertSet('data.first_source.processing_mode', '720p_compact')
            ->set('data.title', 'Kampala Nights')
            ->set('data.description', 'A local feature.')
            ->set('data.release_date', '2024-01-05')
            ->set('data.metadata_source', 'manual')
            ->call('create')
            ->assertHasNoFormErrors();

        $movie = Movie::query()->where('title', 'Kampala Nights')->sole();
        $this->assertNull($movie->tmdb_id);
        $this->assertNull($movie->vj_id);
        $this->assertEquals(1200, $movie->price_rent);
        $this->assertSame(0, ContentEnrichment::query()->count(), 'No TMDB enrichment without a TMDB ID.');
    }

    public function test_invalid_link_is_reported_inline_before_anything_is_written(): void
    {
        $this->signInAdmin();
        $this->vjTranslated();
        $vj = $this->vjJunior();

        Livewire::test(CreateMovie::class)
            ->set('data.vj_id', $vj->id)
            ->set('data.tmdb_id', 550)
            ->set('data.first_source.link', 'https://t.me/somechannel')
            ->call('create')
            ->assertHasErrors(['data.first_source.link']);

        Livewire::test(CreateMovie::class)
            ->set('data.vj_id', $vj->id)
            ->set('data.tmdb_id', 550)
            ->set('data.first_source.type', 'url')
            ->set('data.first_source.link', 'https://t.me/c/2489865945/45')
            ->call('create')
            ->assertHasErrors(['data.first_source.link']);

        Livewire::test(CreateMovie::class)
            ->set('data.vj_id', $vj->id)
            ->set('data.tmdb_id', 550)
            ->set('data.first_source.type', 'telescope_remote_url')
            ->set('data.first_source.link', 'http://127.0.0.1/admin.mp4')
            ->call('create')
            ->assertHasErrors(['data.first_source.link']);

        $this->assertSame(0, Movie::query()->count());
        $this->assertSame(0, VideoSource::query()->count());
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://teletyde.example'));
    }

    public function test_remote_url_import_defaults_to_direct_transfer_instead_of_the_telegram_preset(): void
    {
        $this->signInAdmin();
        $this->vjTranslated();
        $vj = $this->vjJunior();

        Livewire::test(CreateMovie::class)
            ->set('data.vj_id', $vj->id)
            ->assertSet('data.first_source.processing_mode', '720p_compact')
            ->set('data.first_source.type', 'telescope_remote_url')
            ->assertSet('data.first_source.processing_mode', 'direct_transfer')
            ->set('data.first_source.type', 'telescope')
            ->assertSet('data.first_source.processing_mode', '720p_compact')
            ->set('data.first_source.type', 'telescope_remote_url')
            ->set('data.tmdb_id', 550)
            ->set('data.first_source.link', 'https://cdn.example.test/fight-club.mp4')
            ->call('create')
            ->assertHasNoFormErrors();

        $source = VideoSource::query()->sole();
        $this->assertSame('telescope_remote_url', $source->type);
        $this->assertSame('direct_transfer', $source->metadata['processing']['mode']);
    }

    public function test_direct_url_source_waits_for_verification(): void
    {
        $this->signInAdmin();
        $this->vjTranslated();
        $vj = $this->vjJunior();
        Http::fake(['https://cdn.example.test/*' => Http::response('', 200, ['Content-Type' => 'video/mp4', 'Content-Length' => '1000'])]);

        Livewire::test(CreateMovie::class)
            ->set('data.vj_id', $vj->id)
            ->set('data.tmdb_id', 550)
            ->set('data.first_source.type', 'url')
            ->set('data.first_source.link', 'https://cdn.example.test/fight-club.mp4')
            ->call('create')
            ->assertHasNoFormErrors();

        $source = VideoSource::query()->sole();
        $this->assertSame('url', $source->type);
        $this->assertSame('https://cdn.example.test/fight-club.mp4', $source->url);
        $this->assertContains($source->metadata['verification']['status'] ?? null, ['verified', 'failed']);
        $this->assertNull($source->file_size);
    }

    public function test_duplicate_tmdb_and_vj_is_blocked_but_another_vj_is_allowed(): void
    {
        $this->signInAdmin();
        $this->vjTranslated();
        $vj = $this->vjJunior();
        $other = VJ::query()->create(['name' => 'VJ Emmy', 'slug' => 'vj-emmy']);

        Livewire::test(CreateMovie::class)
            ->set('data.vj_id', $vj->id)->set('data.tmdb_id', 550)
            ->call('create')->assertHasNoFormErrors();

        Livewire::test(CreateMovie::class)
            ->set('data.vj_id', $vj->id)->set('data.tmdb_id', 550)
            ->set('data.first_source.link', 'https://t.me/c/2489865945/46')
            ->call('create')
            ->assertNotified('Not created: already exists');

        $this->assertSame(1, Movie::query()->where('tmdb_id', 550)->where('vj_id', $vj->id)->count());
        $this->assertSame(0, VideoSource::query()->count(), 'The rolled-back duplicate left no source behind.');

        Livewire::test(CreateMovie::class)
            ->set('data.vj_id', $other->id)->set('data.tmdb_id', 550)
            ->call('create')->assertHasNoFormErrors();

        $slugs = Movie::query()->where('tmdb_id', 550)->orderBy('id')->pluck('slug')->all();
        $this->assertSame(['fight-club-vj-junior', 'fight-club-vj-emmy'], $slugs);
    }

    public function test_create_another_keeps_vj_and_template_and_resets_everything_else(): void
    {
        $admin = $this->signInAdmin();
        $this->vjTranslated();
        $vj = $this->vjJunior();
        $free = app(ContentTemplateService::class)->save([
            'vj_id' => $vj->id, 'name' => 'Free', 'scope' => 'both', 'settings' => ['is_free' => true],
        ], $admin);

        $page = Livewire::test(CreateMovie::class)
            ->set('data.template_key', 'tpl:'.$free->id)
            ->set('data.tmdb_id', 550)
            ->set('data.first_source.link', 'https://t.me/c/2489865945/45')
            ->set('data.send_push_on_save', false);
        $firstKey = $page->get('data.submission_key');

        $page->call('createAnother')->assertHasNoFormErrors()
            ->assertSet('data.vj_id', $vj->id)
            ->assertSet('data.template_key', 'tpl:'.$free->id)
            ->assertSet('data.is_free', true)
            ->assertSet('data.title', null)
            ->assertSet('data.tmdb_id', null)
            ->assertSet('data.first_source.link', null)
            ->assertSet('data.send_push_on_save', false);
        $this->assertNotSame($firstKey, $page->get('data.submission_key'));

        $page->callAction('startFresh')
            ->assertSet('data.vj_id', null)
            ->assertSet('data.template_key', null)
            ->assertSet('data.is_free', false);
    }

    public function test_changing_vj_replaces_inherited_settings_but_keeps_overrides(): void
    {
        $admin = $this->signInAdmin();
        $this->vjTranslated();
        $vj = $this->vjJunior();
        $other = VJ::query()->create(['name' => 'VJ Emmy', 'slug' => 'vj-emmy']);
        app(ContentTemplateService::class)->save([
            'vj_id' => $other->id, 'name' => 'Cheap', 'scope' => 'both', 'settings' => ['price_rent' => 800, 'is_featured' => false], 'is_default' => true,
        ], $admin);

        Livewire::test(CreateMovie::class)
            ->set('data.template_key', 'std:'.$vj->id)
            ->set('data.price_buy', '4000')
            ->set('data.vj_id', $other->id)
            ->assertSet('data.template_key', fn ($key) => str_starts_with((string) $key, 'tpl:'))
            ->assertSet('data.price_rent', '800')
            ->assertSet('data.is_featured', false)
            ->assertSet('data.price_buy', '4000')
            ->assertNotified('Your edits were kept');
    }

    public function test_staff_without_movie_create_permission_cannot_open_quick_create(): void
    {
        $role = Role::query()->create(['name' => 'viewer', 'display_name' => 'Viewer']);
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user)->get('/admin/movies/create')->assertForbidden();
    }

    private function tmdbAndImageRequests(): int
    {
        return Http::recorded()->filter(fn ($pair): bool => ! str_starts_with($pair[0]->url(), 'https://teletyde.example'))->count();
    }
}
