<?php

namespace Tests\Feature\VjTemplates;

use App\Models\Category;
use App\Models\ContentTemplate;
use App\Models\Role;
use App\Models\User;
use App\Models\VJ;
use App\Services\ContentCreation\ContentTemplateService;
use App\Services\ContentCreation\TemplateFormState;
use App\Services\ContentCreation\TemplateSettings;
use App\Services\ContentCreation\TitleAccessRules;
use App\Services\ContentCreation\TmdbTitleLookup;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ContentTemplateServiceTest extends TestCase
{
    use QuickCreateFixtures;
    use RefreshDatabase;

    public function test_every_vj_has_a_computed_standard_with_the_agreed_defaults(): void
    {
        $category = $this->vjTranslated();
        $vj = $this->vjJunior();

        $standard = app(ContentTemplateService::class)->effectiveDefault($vj->id, 'movie');

        $this->assertTrue($standard->isComputed());
        $this->assertSame('std:'.$vj->id, $standard->key);
        $this->assertSame('VJ Junior / Standard (default)', $standard->label());
        $this->assertSame([
            'category_id' => $category->id,
            'is_free' => false,
            'is_premium' => true,
            'price_rent' => 1200,
            'price_buy' => 3200,
            'is_featured' => true,
            'download_enabled' => true,
            'metadata_source' => 'tmdb',
            'source_type' => 'telescope',
            'source_quality' => '720p',
            'source_format' => 'mp4',
            'source_storage_target' => 'auto',
            'source_processing_mode' => '720p_compact',
        ], $standard->settings);
        $this->assertSame(26, TemplateSettings::rfForMode('720p_compact'));
    }

    public function test_category_is_resolved_by_slug_not_by_a_fixed_id(): void
    {
        Category::query()->create(['name' => 'Drama', 'slug' => 'drama']);
        $this->assertNull(TemplateSettings::vjTranslatedCategoryId());
        $this->assertNull(TemplateSettings::base('movie')['category_id']);

        $category = $this->vjTranslated();
        $this->assertSame($category->id, TemplateSettings::vjTranslatedCategoryId());
    }

    public function test_free_templates_turn_premium_off_and_clear_prices_and_ambiguity_never_gives_content_away(): void
    {
        $free = TemplateSettings::validate(['is_free' => true, 'is_premium' => true, 'price_rent' => 1200, 'price_buy' => 3200], 'movie');
        // Both flags together is ambiguous: keep it paid.
        $this->assertFalse($free['is_free']);
        $this->assertTrue($free['is_premium']);

        $free = TemplateSettings::validate(['is_free' => true, 'is_premium' => false, 'price_rent' => 1200, 'price_buy' => '3200'], 'movie');
        $this->assertSame(['is_free' => true, 'is_premium' => false, 'price_rent' => null, 'price_buy' => null], $free);

        // Zero/false stay distinct from missing.
        $this->assertSame(['price_rent' => 0, 'is_premium' => false], TitleAccessRules::enforce(['price_rent' => 0, 'is_premium' => false]));
        $this->assertSame([], TitleAccessRules::enforce([]));
    }

    public function test_templates_store_only_allowlisted_settings(): void
    {
        $admin = $this->signInAdmin();
        $this->vjTranslated();
        $vj = $this->vjJunior();

        $template = app(ContentTemplateService::class)->save([
            'vj_id' => $vj->id,
            'name' => 'Special',
            'scope' => 'movie',
            'settings' => [
                'price_rent' => 2000,
                'price_buy' => 5000,
                'title' => 'Leaked title',
                'tmdb_id' => 550,
                'slug' => 'leaked',
                'video_url' => 'https://example.test/v.mp4',
                'telegram_url' => 'https://t.me/c/1/2',
                'send_push_on_save' => true,
                'processing_ignore_dimensions' => true,
                'api_token' => 'secret',
            ],
        ], $admin);

        $this->assertSame(['price_rent' => 2000, 'price_buy' => 5000], $template->settings);
        $resolved = app(ContentTemplateService::class)->resolve('tpl:'.$template->id, 'movie');
        $this->assertSame(2000, $resolved->settings['price_rent']);
        $this->assertSame('720p_compact', $resolved->settings['source_processing_mode']);
        $this->assertArrayNotHasKey('title', $resolved->settings);
    }

    public function test_invalid_settings_and_duplicate_names_are_rejected(): void
    {
        $admin = $this->signInAdmin();
        $vj = $this->vjJunior();
        $service = app(ContentTemplateService::class);

        try {
            $service->save(['vj_id' => $vj->id, 'name' => 'Bad', 'scope' => 'movie', 'settings' => ['source_processing_mode' => 'custom']], $admin);
            $this->fail('Custom processing must not be allowed in templates.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('source_processing_mode', $exception->errors());
        }

        $service->save(['vj_id' => $vj->id, 'name' => 'Free', 'scope' => 'both', 'settings' => ['is_free' => true]], $admin);
        $this->expectException(ValidationException::class);
        $service->save(['vj_id' => $vj->id, 'name' => ' Free ', 'scope' => 'movie', 'settings' => []], $admin);
    }

    public function test_one_deterministic_default_per_vj_and_kind(): void
    {
        $admin = $this->signInAdmin();
        $vj = $this->vjJunior();
        $service = app(ContentTemplateService::class);

        $both = $service->save(['vj_id' => $vj->id, 'name' => 'Both', 'scope' => 'both', 'settings' => [], 'is_default' => true], $admin);
        $movie = $service->save(['vj_id' => $vj->id, 'name' => 'Movies', 'scope' => 'movie', 'settings' => ['price_rent' => 1500]], $admin);

        $this->assertSame($both->id, $service->effectiveDefault($vj->id, 'movie')->templateId);

        $service->setDefault($movie, $admin);
        // A default scoped exactly to movies beats a "both" default; TV keeps "both".
        $this->assertSame($movie->id, $service->effectiveDefault($vj->id, 'movie')->templateId);
        $this->assertSame($both->id, $service->effectiveDefault($vj->id, 'tv')->templateId);

        // Setting a "both" default clears the overlapping movie default.
        $service->setDefault($both, $admin);
        $this->assertFalse((bool) $movie->fresh()->is_default);
        $this->assertSame($both->id, $service->effectiveDefault($vj->id, 'movie')->templateId);

        // Archiving the default falls back to the computed Standard.
        $service->archive($both->fresh(), $admin);
        $this->assertTrue($service->effectiveDefault($vj->id, 'tv')->isComputed());
        $this->assertNull($service->resolve('tpl:'.$both->id, 'tv'));
        $this->assertNull($service->resolve('tpl:'.$movie->id, 'tv'), 'A movie-only template is not offered for TV.');

        $copy = $service->duplicate($movie->fresh(), $admin);
        $this->assertSame('Movies (copy)', $copy->name);
        $this->assertSame(1500, $copy->settings['price_rent']);
    }

    public function test_staff_without_template_permission_cannot_save_templates(): void
    {
        $role = Role::query()->create(['name' => 'movie_manager', 'display_name' => 'Movie manager']);
        $user = User::factory()->create(['role_id' => $role->id]);
        $vj = $this->vjJunior();

        $this->expectException(AuthorizationException::class);
        app(ContentTemplateService::class)->save(['vj_id' => $vj->id, 'name' => 'X', 'scope' => 'movie', 'settings' => []], $user);
    }

    public function test_form_layering_keeps_staff_overrides_and_reports_conflicts(): void
    {
        $applied = ['price_rent' => '1200', 'is_featured' => true, 'is_premium' => true, 'is_free' => false];
        $current = ['price_rent' => '1500', 'is_featured' => true, 'is_premium' => true, 'is_free' => false, 'title' => 'From TMDB'];
        $incoming = ['price_rent' => '1000', 'is_featured' => false, 'is_premium' => true, 'is_free' => false];

        $result = TemplateFormState::merge($current, $applied, $incoming);

        $this->assertSame(['price_rent'], $result['conflicts']);
        $this->assertArrayNotHasKey('price_rent', $result['values']);
        $this->assertFalse($result['values']['is_featured']);
        $this->assertArrayNotHasKey('title', $result['values'], 'TMDB-owned fields are never touched.');

        $replaced = TemplateFormState::merge($current, $applied, $incoming, replaceOverrides: true);
        $this->assertSame('1000', $replaced['values']['price_rent']);

        // A free template over a paid override stays valid.
        $free = TemplateFormState::merge(
            ['is_free' => false, 'is_premium' => true, 'price_rent' => '1200', 'price_buy' => '3200'],
            ['is_free' => false, 'is_premium' => true, 'price_rent' => '1200', 'price_buy' => '3200'],
            ['is_free' => true, 'is_premium' => false, 'price_rent' => null, 'price_buy' => null],
        );
        $this->assertSame(['is_free' => true, 'is_premium' => false, 'price_rent' => null, 'price_buy' => null], $free['values']);
    }

    public function test_tmdb_years_are_never_invented(): void
    {
        $this->assertNull(TmdbTitleLookup::year(''));
        $this->assertNull(TmdbTitleLookup::year(null));
        $this->assertNull(TmdbTitleLookup::year('1970-01-01x'));
        $this->assertNull(TmdbTitleLookup::releaseDate('2023-02-30'));
        $this->assertSame('1999', TmdbTitleLookup::year('1999-10-15'));
        $this->assertSame(
            'Fight Club (year unknown) · EN · TMDB #551',
            TmdbTitleLookup::optionLabel(['id' => 551, 'title' => 'Fight Club', 'original_title' => 'Fight Club', 'date' => '', 'language' => 'en']),
        );
    }

    public function test_template_options_include_the_computed_standard_and_saved_variants(): void
    {
        $admin = $this->signInAdmin();
        $vj = $this->vjJunior();
        $other = VJ::query()->create(['name' => 'VJ Emmy', 'slug' => 'vj-emmy']);
        $free = app(ContentTemplateService::class)->save(['vj_id' => $vj->id, 'name' => 'Free', 'scope' => 'both', 'settings' => ['is_free' => true]], $admin);

        $options = app(ContentTemplateService::class)->optionsFor('movie', $vj->id);
        $this->assertSame([
            'std:'.$vj->id => 'VJ Junior / Standard (default)',
            'tpl:'.$free->id => 'VJ Junior / Free',
        ], $options);

        $search = app(ContentTemplateService::class)->optionsFor('movie', null, 'Emmy');
        $this->assertSame(['std:'.$other->id => 'VJ Emmy / Standard (default)'], $search);
        $this->assertSame(ContentTemplate::SCOPE_BOTH, $free->scope);
    }
}
