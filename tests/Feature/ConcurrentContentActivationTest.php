<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\TVShow;
use App\Models\VideoSource;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ConcurrentContentActivationTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('naraboxt_lara_testing', DB::connection()->getDatabaseName());
    }

    protected function tearDown(): void
    {
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public function test_two_workers_publish_the_same_show_once(): void
    {
        $waiting = ['publication_status' => 'awaiting_source', 'is_active' => false, 'editorial_status' => 'approved'];
        $show = TVShow::factory()->create($waiting);
        $season = $show->seasons()->create(['number' => 1, 'media_id' => Movie::factory()->create()->id]);
        $workers = [];
        $database = DB::connection()->getDatabaseName();
        $this->assertSame('naraboxt_lara_testing', $database);
        foreach ([1, 2] as $number) {
            $episode = $season->episodes()->create(['number' => $number, 'title' => "Episode $number"] + $waiting);
            $source = VideoSource::withoutEvents(fn () => $episode->videoSources()->create([
                'type' => 'url', 'url' => 'https://example.test/movie.mp4', 'is_active' => true,
                'health_status' => 'healthy', 'verified_at' => now(),
            ]));
            $workers[] = new Process([PHP_BINARY, '-r', <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Support\Facades\Event::fake([App\Events\ShowPublished::class, App\Events\EpisodePublished::class]);
app(App\Services\ContentAutoActivationService::class)->evaluate(App\Models\VideoSource::findOrFail($argv[1]), true);
echo Illuminate\Support\Facades\Event::dispatched(App\Events\ShowPublished::class)->count();
PHP
                , (string) $source->id], base_path(), ['APP_ENV' => 'testing', 'DB_DATABASE' => $database,
                    'DB_CONNECTION' => 'mysql', 'DB_HOST' => config('database.connections.mysql.host'),
                    'DB_USERNAME' => config('database.connections.mysql.username'),
                    'DB_PASSWORD' => (string) config('database.connections.mysql.password')]);
        }
        DB::transaction(function () use ($workers, $show) {
            TVShow::query()->lockForUpdate()->findOrFail($show->id);
            foreach ($workers as $worker) {
                $worker->start();
            }
            usleep(500000);
        });
        $events = 0;
        foreach ($workers as $worker) {
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $events += (int) $worker->getOutput();
        }
        $this->assertSame(1, $events);
        $this->assertSame(2, $season->episodes()->where('is_active', true)->count());
    }
}
