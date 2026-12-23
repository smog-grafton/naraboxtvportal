<?php

namespace Tests\Feature\VjTemplates;

use App\Filament\Resources\ContentTemplateResource\Pages\CreateContentTemplate;
use App\Filament\Resources\ContentTemplateResource\Pages\ListContentTemplates;
use App\Filament\Resources\MovieResource\Pages\CreateMovie;
use App\Filament\Resources\MovieResource\Pages\EditMovie;
use App\Filament\Resources\MovieResource\RelationManagers\VideoSourcesRelationManager;
use App\Models\ContentTemplate;
use App\Models\Movie;
use App\Models\VideoSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class TemplateAndSourceAdminTest extends TestCase
{
    use QuickCreateFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeTmdb();
        $this->fakeTeletyde();
    }

    public function test_admin_manages_templates_through_the_filament_resource(): void
    {
        $this->signInAdmin();
        $this->vjTranslated();
        $vj = $this->vjJunior();

        $this->get('/admin/content-templates')->assertOk();

        Livewire::test(CreateContentTemplate::class)
            ->assertSet('data.settings.price_rent', 1200)
            ->set('data.vj_id', $vj->id)
            ->set('data.name', 'Free')
            ->set('data.scope', 'both')
            ->set('data.settings.is_free', true)
            ->call('create')
            ->assertHasNoFormErrors();

        $template = ContentTemplate::query()->sole();
        $this->assertTrue($template->settings['is_free']);
        $this->assertNull($template->settings['price_rent']);
        $this->assertFalse($template->settings['is_premium']);

        Livewire::test(ListContentTemplates::class)
            ->callTableAction('setDefault', $template)
            ->callTableAction('duplicate', $template)
            ->callTableAction('archive', $template);

        $this->assertNotNull($template->fresh()->archived_at);
        $this->assertFalse((bool) $template->fresh()->is_default);
        $this->assertSame(1, ContentTemplate::query()->whereNull('archived_at')->count());
    }

    public function test_save_as_template_from_an_unsaved_create_form(): void
    {
        $this->signInAdmin();
        $this->vjTranslated();
        $vj = $this->vjJunior();

        Livewire::test(CreateMovie::class)
            ->set('data.vj_id', $vj->id)
            ->set('data.title', 'Unsaved title')
            ->set('data.price_rent', '1500')
            ->set('data.first_source.processing_mode', '720p_extra_compact')
            ->set('data.first_source.link', 'https://t.me/c/1/2')
            ->callAction('saveAsTemplate', ['name' => 'Premium 1500', 'scope' => 'movie', 'is_default' => true])
            ->assertHasNoActionErrors()
            ->assertSet('data.template_key', fn ($key) => str_starts_with((string) $key, 'tpl:'));

        $template = ContentTemplate::query()->sole();
        $this->assertSame('Premium 1500', $template->name);
        $this->assertTrue((bool) $template->is_default);
        $this->assertSame(1500, $template->settings['price_rent']);
        $this->assertSame('720p_extra_compact', $template->settings['source_processing_mode']);
        $this->assertArrayNotHasKey('title', $template->settings);
        $this->assertStringNotContainsString('t.me', json_encode($template->settings));
        $this->assertSame(0, Movie::query()->count(), 'Saving a template creates no content.');
    }

    public function test_relation_manager_create_uses_title_defaults_and_the_shared_action(): void
    {
        $this->signInAdmin();
        $vj = $this->vjJunior();
        $movie = Movie::factory()->create(['vj_id' => $vj->id, 'source_defaults' => [
            'type' => 'telescope', 'quality' => '720p', 'format' => 'mp4', 'storage_target' => 'auto', 'processing_mode' => '720p_compact',
        ]]);

        Livewire::test(VideoSourcesRelationManager::class, ['ownerRecord' => $movie, 'pageClass' => EditMovie::class])
            ->mountTableAction('create')
            ->assertTableActionDataSet([
                'type' => 'telescope',
                'quality' => '720p',
                'format' => 'mp4',
                'nbx_storage_target' => 'auto',
                'processing.mode' => '720p_compact',
                'processing.rf' => 26,
                'processing.ignore_dimensions' => false,
                'file_size' => null,
                'duration_seconds' => null,
            ])
            ->setTableActionData(['url' => 'https://t.me/c/2489865945/99'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $source = VideoSource::query()->sole();
        $this->assertSame('telescope', $source->type);
        $this->assertSame('relation_manager', $source->metadata['created_via']);
        $this->assertNull($source->file_size, 'No synthetic 380 MB placeholder.');
        $this->assertNull($source->duration_seconds, 'No synthetic 2 h placeholder.');
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://teletyde.example/api/worker/telescope/jobs'
            && (int) $request->data()['processing']['rf'] === 26);
    }

    public function test_retry_submission_action_requeues_a_failed_dispatch(): void
    {
        $this->signInAdmin();
        $movie = Movie::factory()->create();
        $source = VideoSource::query()->create([
            'sourceable_type' => Movie::class, 'sourceable_id' => $movie->id, 'type' => 'telescope', 'quality' => '720p', 'format' => 'mp4',
            'is_active' => false,
            'metadata' => [
                'telescope_status' => 'failed', 'telegram_url' => 'https://t.me/c/2489865945/45',
                'processing' => ['mode' => '720p_compact'], 'requested_active' => true,
                'dispatch' => ['status' => 'failed', 'operation_id' => 'op-old', 'attempts' => 5],
            ],
        ]);

        Livewire::test(VideoSourcesRelationManager::class, ['ownerRecord' => $movie, 'pageClass' => EditMovie::class])
            ->assertTableActionVisible('telescope_retry_submission', $source)
            ->assertTableActionHidden('telescope_retry', $source)
            ->callTableAction('telescope_retry_submission', $source);

        $fresh = $source->fresh();
        $this->assertSame('dispatched', $fresh->metadata['dispatch']['status']);
        $this->assertNotSame('op-old', $fresh->metadata['dispatch']['operation_id']);
        $this->assertNotEmpty($fresh->processing_job_id);
    }
}
