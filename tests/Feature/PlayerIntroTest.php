<?php

namespace Tests\Feature;

use App\Filament\Resources\PlayerIntroResource;
use App\Filament\Resources\PlayerIntroResource\Pages\CreatePlayerIntro;
use App\Filament\Resources\PlayerIntroResource\Pages\EditPlayerIntro;
use App\Filament\Resources\PlayerIntroResource\Pages\ListPlayerIntros;
use App\Models\Permission;
use App\Models\PlayerIntro;
use App\Models\Role;
use App\Models\User;
use App\Support\AdminPermissionRegistry;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PlayerIntroTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api.enabled' => false]);
    }

    private function lineup(string $platform = 'nextjs_web'): array
    {
        return array_column($this->getJson("/api/v1/bootstrap?platform={$platform}")->assertOk()->json('data.player_intros') ?? [], 'built_in');
    }

    public function test_new_year_plays_until_the_end_of_10_january_in_kampala_then_the_standard_intro(): void
    {
        $this->travelTo(Carbon::parse('2027-01-10 23:59:00', 'Africa/Kampala'));
        $this->assertSame(['new_year_2027', 'standard'], $this->lineup());
        $this->assertSame('new_year_2027', PlayerIntro::playing()?->built_in);

        $this->travelTo(Carbon::parse('2027-01-11 00:01:00', 'Africa/Kampala'));
        $this->assertSame(['standard'], $this->lineup());
        $this->assertSame('standard', PlayerIntro::playing()?->built_in);
    }

    public function test_only_the_website_is_told_about_intros(): void
    {
        foreach (['android_mobile', 'ios', 'android_tv'] as $platform) {
            $this->getJson("/api/v1/bootstrap?platform={$platform}")->assertOk()->assertJsonMissingPath('data.player_intros');
        }
    }

    public function test_a_coming_intro_is_announced_with_its_dates_and_wins_once_it_starts(): void
    {
        $this->travelTo(Carbon::parse('2027-03-01 12:00:00', 'UTC'));
        $easter = PlayerIntro::query()->create([
            'name' => 'Easter', 'video_path' => 'https://cdn.example.com/easter.mp4',
            'starts_at' => '2027-03-26 21:00:00', 'ends_at' => '2027-03-29 21:00:00', 'is_active' => true,
        ]);

        $this->getJson('/api/v1/bootstrap?platform=nextjs_web')->assertOk()
            ->assertJsonPath('data.player_intros.0.id', $easter->id)
            ->assertJsonPath('data.player_intros.0.video_url', 'https://cdn.example.com/easter.mp4')
            ->assertJsonPath('data.player_intros.0.starts_at', '2027-03-26T21:00:00+00:00');
        $this->assertSame('standard', PlayerIntro::playing()?->built_in);

        $this->travelTo(Carbon::parse('2027-03-27 12:00:00', 'UTC'));
        $this->assertTrue($easter->is(PlayerIntro::playing()));
    }

    public function test_switching_every_intro_off_sends_an_empty_list_and_a_new_etag(): void
    {
        $etag = $this->getJson('/api/v1/bootstrap?platform=nextjs_web')->headers->get('ETag');
        PlayerIntro::query()->get()->each->update(['is_active' => false]);

        $response = $this->withHeader('If-None-Match', $etag)->getJson('/api/v1/bootstrap?platform=nextjs_web');
        $response->assertOk()->assertJsonPath('data.player_intros', []);
    }

    public function test_the_feed_survives_a_missing_table(): void
    {
        PlayerIntro::addGlobalScope('gone', fn ($query) => $query->from('player_intros_not_migrated_yet'));
        try {
            $this->getJson('/api/v1/bootstrap?platform=nextjs_web')->assertOk()
                ->assertJsonPath('data.platform', 'nextjs_web')
                ->assertJsonMissingPath('data.player_intros');
        } finally {
            PlayerIntro::clearBootedModels();
            PlayerIntro::setAllGlobalScopes([]);
        }
    }

    public function test_an_intro_needs_a_video_and_sensible_dates(): void
    {
        foreach ([
            ['name' => 'No video'],
            ['name' => 'Backwards', 'built_in' => 'standard', 'starts_at' => '2027-02-02', 'ends_at' => '2027-02-01'],
        ] as $attributes) {
            try {
                PlayerIntro::query()->create($attributes);
                $this->fail("{$attributes['name']} was saved.");
            } catch (ValidationException) {
                $this->assertDatabaseMissing('player_intros', ['name' => $attributes['name']]);
            }
        }
    }

    public function test_an_admin_schedules_an_intro_in_kampala_time(): void
    {
        $this->travelTo(Carbon::parse('2027-01-02 09:00:00', 'UTC'));
        $this->signIn('admin');

        $newYear = PlayerIntro::query()->where('built_in', 'new_year_2027')->sole();
        $standard = PlayerIntro::query()->where('built_in', 'standard')->sole();
        Livewire::test(ListPlayerIntros::class)
            ->assertCanSeeTableRecords([$newYear, $standard])
            ->assertTableColumnStateSet('status', 'Playing now', $newYear)
            ->assertTableColumnStateSet('status', 'Waiting its turn', $standard);

        Livewire::test(CreatePlayerIntro::class)
            ->set('data.name', 'Independence Day')
            ->set('data.built_in', 'standard')
            ->set('data.starts_at', '2027-10-09 00:00')
            ->set('data.ends_at', '2027-10-10 00:00')
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame('2027-10-08T21:00:00+00:00', PlayerIntro::query()->where('name', 'Independence Day')->sole()->starts_at->toIso8601String());

        Livewire::test(EditPlayerIntro::class, ['record' => $newYear->getRouteKey()])
            ->set('data.is_active', false)
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertTrue($standard->is(PlayerIntro::playing()));
    }

    public function test_an_intro_can_be_kept_to_films_or_episodes_and_shown_less_often(): void
    {
        $this->travelTo(Carbon::parse('2027-02-01 12:00:00', 'UTC'));
        $films = PlayerIntro::query()->create([
            'name' => 'Premiere week', 'built_in' => 'new_year_2027', 'plays_before' => 'movies', 'frequency' => 'day',
            'starts_at' => '2027-02-01 00:00:00', 'ends_at' => '2027-02-08 00:00:00',
        ]);
        $standard = PlayerIntro::query()->where('built_in', 'standard')->sole();

        $this->assertTrue($films->is(PlayerIntro::playing('movies')));
        $this->assertTrue($standard->is(PlayerIntro::playing('episodes')));
        $this->getJson('/api/v1/bootstrap?platform=nextjs_web')->assertOk()
            ->assertJsonPath('data.player_intros.0.plays_before', 'movies')
            ->assertJsonPath('data.player_intros.0.frequency', 'day')
            ->assertJsonPath('data.player_intros.1.plays_before', 'all')
            ->assertJsonPath('data.player_intros.1.frequency', 'always');

        $this->signIn('admin');
        Livewire::test(ListPlayerIntros::class)
            ->assertTableColumnStateSet('status', 'Playing now', $films)
            ->assertTableColumnStateSet('status', 'Playing now', $standard);
        Livewire::test(EditPlayerIntro::class, ['record' => $films->getRouteKey()])
            ->set('data.plays_before', 'episodes')
            ->set('data.frequency', 'visit')
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(['episodes', 'visit'], [$films->refresh()->plays_before, $films->frequency]);
    }

    public function test_the_switch_in_the_list_reaches_the_website(): void
    {
        $this->travelTo(Carbon::parse('2027-01-02 09:00:00', 'UTC'));
        $newYear = PlayerIntro::query()->where('built_in', 'new_year_2027')->sole();
        $this->assertSame(['new_year_2027', 'standard'], $this->lineup());

        $admin = $this->signIn('admin');
        Livewire::test(ListPlayerIntros::class)
            ->call('updateTableColumnState', 'is_active', (string) $newYear->getKey(), false)
            ->assertTableColumnStateSet('status', 'Off', $newYear->refresh());

        $this->assertSame(['standard'], $this->lineup());
        $this->assertSame(2, $newYear->revision);
        $this->assertDatabaseHas('operational_audit_logs', [
            'event' => 'PlayerIntro.updated', 'auditable_id' => (string) $newYear->getKey(), 'actor_id' => $admin->id,
        ]);

        Livewire::test(ListPlayerIntros::class)->call('updateTableColumnState', 'is_active', (string) $newYear->getKey(), true);
        $this->assertSame(['new_year_2027', 'standard'], $this->lineup());
    }

    public function test_staff_who_may_only_look_cannot_use_the_switch(): void
    {
        $newYear = PlayerIntro::query()->where('built_in', 'new_year_2027')->sole();
        $this->signIn('intro_viewer', [AdminPermissionRegistry::ACCESS_ADMIN, AdminPermissionRegistry::resourcePermission(PlayerIntroResource::class, 'view')]);

        Livewire::test(ListPlayerIntros::class)
            ->assertCanSeeTableRecords([$newYear])
            ->call('updateTableColumnState', 'is_active', (string) $newYear->getKey(), false);

        $this->assertTrue($newYear->refresh()->is_active);
    }

    public function test_the_preview_plays_ready_made_and_uploaded_intros(): void
    {
        config(['app.frontend_url' => 'https://naraboxtv.test']);
        $this->signIn('admin');
        $newYear = PlayerIntro::query()->where('built_in', 'new_year_2027')->sole();
        $uploaded = PlayerIntro::query()->create(['name' => 'Easter', 'video_path' => 'https://cdn.example.com/easter.mp4']);

        Livewire::test(ListPlayerIntros::class)
            ->mountTableAction('preview', $newYear)
            ->assertSeeHtml('src="https://naraboxtv.test/assets/video/intros/new-year-2027-v1-1080.mp4"')
            ->unmountTableAction()
            ->mountTableAction('preview', $uploaded)
            ->assertSeeHtml('src="https://cdn.example.com/easter.mp4"');

        config(['app.frontend_url' => null]);
        Livewire::test(ListPlayerIntros::class)
            ->mountTableAction('preview', $newYear)
            ->assertSee('This video has no address yet');
    }

    public function test_every_ready_made_intro_can_be_previewed(): void
    {
        config(['app.frontend_url' => 'https://naraboxtv.test']);
        foreach (array_keys(PlayerIntro::BUILT_IN) as $key) {
            $this->assertNotNull((new PlayerIntro(['built_in' => $key]))->previewUrl(), $key);
        }
    }

    /** @param array<int, string> $permissions */
    private function signIn(string $role, array $permissions = []): User
    {
        $role = Role::query()->firstOrCreate(['name' => $role], ['display_name' => $role]);
        foreach ($permissions as $permission) {
            $role->permissions()->syncWithoutDetaching(Permission::query()->firstOrCreate(['name' => $permission], ['display_name' => $permission, 'group' => 'Tests'])->id);
        }
        $user = User::factory()->create(['role_id' => $role->id]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $user;
    }
}
