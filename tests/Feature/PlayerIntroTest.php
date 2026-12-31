<?php

namespace Tests\Feature;

use App\Filament\Resources\PlayerIntroResource\Pages\CreatePlayerIntro;
use App\Filament\Resources\PlayerIntroResource\Pages\EditPlayerIntro;
use App\Filament\Resources\PlayerIntroResource\Pages\ListPlayerIntros;
use App\Models\PlayerIntro;
use App\Models\Role;
use App\Models\User;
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
        $role = Role::query()->firstOrCreate(['name' => 'admin'], ['display_name' => 'Administrator']);
        $this->actingAs(User::factory()->create(['role_id' => $role->id]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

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
}
