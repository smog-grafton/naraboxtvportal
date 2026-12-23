<?php

namespace Tests\Feature;

use App\Filament\Resources\HeroSlideResource;
use App\Filament\Resources\HeroSlideResource\Pages\CreateHeroSlide;
use App\Filament\Resources\HeroSlideResource\Pages\EditHeroSlide;
use App\Filament\Resources\HeroSlideResource\Pages\ListHeroSlides;
use App\Models\HeroSlide;
use App\Models\Movie;
use App\Models\Role;
use App\Models\TVShow;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

/** Uses the existing dedicated test schema; never migrates or truncates it. */
class HeroSlideAdminTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        HeroSlide::query()->delete();
        $role = Role::query()->firstOrCreate(['name' => 'admin'], ['display_name' => 'Administrator']);
        $this->actingAs(User::factory()->create(['role_id' => $role->id]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_an_editor_features_a_tv_show_for_three_days_and_can_switch_it_to_a_movie(): void
    {
        $this->travelTo(now()->startOfMinute());
        $show = TVShow::factory()->create(['title' => 'Admin Hero Show']);
        $movie = Movie::factory()->create(['title' => 'Admin Hero Movie']);

        Livewire::test(CreateHeroSlide::class)
            ->assertSet('data.expires_at', now()->addDays(3)->format('Y-m-d H:i'))
            ->set('data.content_type', 'tv_show')
            ->set('data.tv_show_id', $show->id)
            ->call('create')
            ->assertHasNoFormErrors();

        $slide = HeroSlide::query()->sole();
        $this->assertSame($show->id, $slide->tv_show_id);
        $this->assertNull($slide->media_id);
        $this->assertTrue($slide->expires_at->equalTo(now()->addDays(3)));

        Livewire::test(EditHeroSlide::class, ['record' => $slide->getRouteKey()])
            ->assertSet('data.content_type', 'tv_show')
            ->set('data.content_type', 'movie')
            ->set('data.media_id', $movie->id)
            ->call('save')
            ->assertHasNoFormErrors();

        $slide->refresh();
        $this->assertSame($movie->id, $slide->media_id);
        $this->assertNull($slide->tv_show_id);
    }

    public function test_the_list_marks_expired_slides_and_features_them_again(): void
    {
        $slide = HeroSlide::query()->create([
            'media_id' => Movie::factory()->create()->id,
            'order' => 0,
            'is_active' => true,
            'expires_at' => now()->subHour(),
        ]);

        Livewire::test(ListHeroSlides::class)
            ->assertCanSeeTableRecords([$slide])
            ->assertTableColumnStateSet('status', 'Expired', $slide)
            ->callTableAction('featureAgain', $slide);

        $this->assertFalse($slide->fresh()->isExpired());
        $this->assertTrue(HeroSlide::query()->live()->whereKey($slide->id)->exists());
    }
}
