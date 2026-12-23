<?php

namespace Tests\Feature;

use App\Models\CmsPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CmsFooterPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['api.enabled' => false]);
    }

    public function test_footer_endpoint_only_returns_published_pages_explicitly_selected_for_the_footer(): void
    {
        CmsPage::query()->create([
            'slug' => 'ios-privacy',
            'title' => 'NaraBox TV – iOS Privacy, Content & Platform Policy',
            'body' => '<p>Policy.</p>',
            'is_published' => true,
            'show_in_footer' => true,
            'footer_label' => 'iOS Privacy',
            'sort_order' => 5,
        ]);
        CmsPage::query()->create([
            'slug' => 'draft-page',
            'title' => 'Draft page',
            'body' => '<p>Draft.</p>',
            'is_published' => false,
            'show_in_footer' => true,
            'footer_label' => 'Do not show',
            'sort_order' => 1,
        ]);
        CmsPage::query()->create([
            'slug' => 'not-footer-page',
            'title' => 'Not footer page',
            'body' => '<p>Hidden.</p>',
            'is_published' => true,
            'show_in_footer' => false,
            'sort_order' => 1,
        ]);

        $this->getJson('/api/v1/pages?footer=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'ios-privacy')
            ->assertJsonPath('data.0.footer_label', 'iOS Privacy');
    }
}
