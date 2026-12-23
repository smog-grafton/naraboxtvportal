<?php

namespace Tests\Feature\VjTemplates;

use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use App\Models\VJ;
use App\Support\Media\PublicHttpUrl;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

/**
 * Shared fixtures: an administrator, the VJ Translated category, VJ Junior,
 * and mocked TMDB / Teletyde HTTP. No real network calls are made.
 */
trait QuickCreateFixtures
{
    protected function signInAdmin(): User
    {
        $role = Role::query()->firstOrCreate(['name' => 'admin'], ['display_name' => 'Administrator']);
        $user = User::factory()->create(['role_id' => $role->id]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $user;
    }

    protected function vjTranslated(): Category
    {
        return Category::query()->firstOrCreate(['slug' => 'vj-translated'], ['name' => 'VJ Translated']);
    }

    protected function vjJunior(): VJ
    {
        return VJ::query()->firstOrCreate(['slug' => 'vj-junior'], ['name' => 'VJ Junior']);
    }

    protected function fakeTeletyde(int $status = 202, ?array $body = null): void
    {
        config()->set('services.telebot.base_url', 'https://teletyde.example');
        config()->set('services.telebot.api_token', 'worker-token');
        config()->set('services.telebot.timeout', 5);
        PublicHttpUrl::resolveHostsUsing(fn (string $host): array => ['93.184.216.34']);

        Http::fake([
            'https://teletyde.example/api/worker/telescope/jobs' => Http::response($body ?? [
                'accepted' => true,
                'job_id' => 'job-'.uniqid(),
                'status' => 'queued',
            ], $status),
            'https://teletyde.example/*' => Http::response(['detail' => 'not found'], 404),
        ]);
    }

    protected function fakeTmdb(): void
    {
        Http::fake([
            'https://api.themoviedb.org/3/search/movie*' => Http::response(['results' => [
                ['id' => 550, 'title' => 'Fight Club', 'original_title' => 'Fight Club', 'release_date' => '1999-10-15', 'original_language' => 'en'],
                ['id' => 551, 'title' => 'Fight Club', 'original_title' => 'Fight Club', 'release_date' => '', 'original_language' => 'en'],
            ]]),
            'https://api.themoviedb.org/3/movie/550*' => Http::response($this->tmdbMovie()),
            'https://api.themoviedb.org/3/tv/1399/season/1*' => Http::response($this->tmdbSeason(1)),
            'https://api.themoviedb.org/3/tv/1399/season/2*' => Http::response($this->tmdbSeason(2)),
            'https://api.themoviedb.org/3/tv/1399*' => Http::response($this->tmdbShow()),
            // Artwork downloads fail in tests; TMDB links are kept.
            'https://image.tmdb.org/*' => Http::response('', 404),
        ]);
    }

    protected function tmdbMovie(): array
    {
        return [
            'id' => 550,
            'title' => 'Fight Club',
            'original_title' => 'Fight Club',
            'overview' => 'An insomniac office worker and a soap maker form an underground club.',
            'poster_path' => '/poster.jpg',
            'backdrop_path' => '/backdrop.jpg',
            'vote_average' => 8.43,
            'vote_count' => 30000,
            'popularity' => 61.4,
            'release_date' => '1999-10-15',
            'runtime' => 139,
            'tagline' => 'Mischief. Mayhem. Soap.',
            'status' => 'Released',
            'budget' => 63000000,
            'revenue' => 100853753,
            'original_language' => 'en',
            'genres' => [['id' => 18, 'name' => 'Drama'], ['id' => 53, 'name' => 'Thriller']],
            'production_countries' => [['iso_3166_1' => 'US', 'name' => 'United States of America']],
            'spoken_languages' => [['english_name' => 'English', 'iso_639_1' => 'en']],
            'credits' => [
                'cast' => [
                    ['id' => 819, 'name' => 'Edward Norton', 'character' => 'Narrator', 'order' => 0, 'profile_path' => '/norton.jpg'],
                    ['id' => 287, 'name' => 'Brad Pitt', 'character' => 'Tyler Durden', 'order' => 1, 'profile_path' => null],
                ],
                'crew' => [
                    ['id' => 7467, 'name' => 'David Fincher', 'job' => 'Director', 'department' => 'Directing'],
                ],
            ],
            'videos' => ['results' => [['id' => 'v1', 'key' => 'SUXWAEX2jlg', 'name' => 'Trailer', 'site' => 'YouTube', 'type' => 'Trailer', 'size' => 1080]]],
            'keywords' => ['keywords' => [['id' => 1, 'name' => 'dual identity']]],
            'release_dates' => ['results' => []],
            'external_ids' => ['imdb_id' => 'tt0137523'],
            'belongs_to_collection' => null,
        ];
    }

    protected function tmdbShow(): array
    {
        return [
            'id' => 1399,
            'name' => 'Game of Thrones',
            'original_name' => 'Game of Thrones',
            'overview' => 'Seven noble families fight for control of Westeros.',
            'poster_path' => '/got.jpg',
            'backdrop_path' => '/got-b.jpg',
            'vote_average' => 8.4,
            'first_air_date' => '2011-04-17',
            'episode_run_time' => [60],
            'original_language' => 'en',
            'number_of_seasons' => 2,
            'number_of_episodes' => 4,
            'genres' => [['id' => 10765, 'name' => 'Sci-Fi & Fantasy']],
            'origin_country' => ['US'],
            'production_countries' => [],
            'spoken_languages' => [['english_name' => 'English']],
            'credits' => ['cast' => [['id' => 22970, 'name' => 'Peter Dinklage', 'character' => 'Tyrion', 'order' => 0, 'profile_path' => null]], 'crew' => []],
            'videos' => ['results' => []],
            'keywords' => ['results' => []],
            'content_ratings' => ['results' => []],
            'external_ids' => ['imdb_id' => 'tt0944947'],
            'seasons' => [
                ['season_number' => 0, 'name' => 'Specials', 'overview' => ''],
                ['season_number' => 1, 'name' => 'Season 1', 'overview' => 'Winter is coming.', 'air_date' => '2011-04-17'],
                ['season_number' => 2, 'name' => 'Season 2', 'overview' => '', 'air_date' => '2012-04-01'],
            ],
        ];
    }

    protected function tmdbSeason(int $number): array
    {
        return [
            'season_number' => $number,
            'name' => 'Season '.$number,
            'air_date' => $number === 1 ? '2011-04-17' : '2012-04-01',
            'episodes' => [
                ['episode_number' => 1, 'name' => 'S'.$number.' Episode One', 'overview' => 'First.', 'runtime' => 62, 'still_path' => '/s.jpg', 'air_date' => '2011-04-17'],
                ['episode_number' => 2, 'name' => 'S'.$number.' Episode Two', 'overview' => 'Second.', 'runtime' => 56, 'still_path' => null, 'air_date' => ''],
            ],
        ];
    }
}
