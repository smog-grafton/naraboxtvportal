<?php

namespace App\Jobs;

use App\Models\Movie;
use App\Models\TVShow;
use App\Services\Catalog\TitleArtworkImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Title logo, poster/backdrop copies and trailer for one title.
 *
 * From the admin (create, save) it runs right after the response is sent, in
 * the same PHP process, so it never waits for a queue worker. From console
 * code (queue workers, imports) it is queued after commit.
 */
class ImportTitleArtwork implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 180;

    public function __construct(public readonly string $kind, public readonly int $titleId) {}

    public static function schedule(Movie|TVShow $title, bool $onlyIfMissing = true): void
    {
        if (! $title->tmdb_id || ! config('services.tmdb.auto_import_artwork', true)) {
            return;
        }
        if ($onlyIfMissing && ! TitleArtworkImporter::needsImport($title)) {
            return;
        }

        $job = new self($title instanceof TVShow ? 'tv' : 'movie', (int) $title->getKey());
        if (app()->runningInConsole()) {
            dispatch($job)->afterCommit();

            return;
        }

        dispatch($job)->afterResponse();
    }

    public function handle(TitleArtworkImporter $importer): void
    {
        $title = $this->kind === 'tv' ? TVShow::query()->find($this->titleId) : Movie::query()->find($this->titleId);
        if (! $title || ! $title->tmdb_id) {
            return;
        }

        try {
            $importer->import($title);
        } catch (\Throwable $exception) {
            // Never break a save over artwork; the backfill command retries.
            Log::warning('Title artwork import failed', [
                'kind' => $this->kind,
                'id' => $this->titleId,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
