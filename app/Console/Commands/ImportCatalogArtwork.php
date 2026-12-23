<?php

namespace App\Console\Commands;

use App\Models\Movie;
use App\Models\TVShow;
use App\Services\Catalog\TitleArtworkImporter;
use App\Services\Catalog\TitleLogoImporter;
use Illuminate\Console\Command;

/**
 * Fill missing title logos, posters/backdrops (stored in the public storage
 * target) and trailers from TMDB. Fill-only: staff uploads are never replaced.
 *
 *   php artisan catalog:import-artwork                     # everything missing, movies + shows
 *   php artisan catalog:import-artwork --type=movies --limit=200
 *   php artisan catalog:import-artwork --only=logos        # logos + artwork, no trailers
 *   php artisan catalog:import-artwork --type=movies --ids=3249,3250
 *   php artisan catalog:import-artwork --dry-run           # count and list only
 */
class ImportCatalogArtwork extends Command
{
    protected $signature = 'catalog:import-artwork
        {--type=all : movies, shows or all}
        {--only=all : all, logos (logo + poster/backdrop) or trailers}
        {--limit=0 : Maximum titles to process (0 = every title that needs it)}
        {--ids= : Comma-separated title IDs to process (use with --type=movies or --type=shows)}
        {--sleep=150 : Milliseconds to wait between titles (TMDB rate limit)}
        {--dry-run : Show what would be imported without changing anything}';

    protected $description = 'Import missing title logos, artwork and trailers from TMDB into catalogue storage';

    public function handle(TitleArtworkImporter $importer): int
    {
        $type = (string) $this->option('type');
        $only = (string) $this->option('only');
        if (! in_array($type, ['all', 'movies', 'shows'], true) || ! in_array($only, ['all', 'logos', 'trailers'], true)) {
            $this->error('Use --type=movies|shows|all and --only=all|logos|trailers.');

            return self::INVALID;
        }

        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $this->option('ids')))));
        if ($ids !== [] && $type === 'all') {
            $this->error('With --ids, also pass --type=movies or --type=shows.');

            return self::INVALID;
        }

        $limit = max(0, (int) $this->option('limit'));
        $sleepMs = max(0, (int) $this->option('sleep'));
        $dryRun = (bool) $this->option('dry-run');
        @set_time_limit(0);

        $tally = ['logo' => [], 'trailers' => []];
        $processed = 0;

        foreach (['movies' => Movie::class, 'shows' => TVShow::class] as $key => $model) {
            if ($type !== 'all' && $type !== $key) {
                continue;
            }

            $query = $ids !== []
                ? $model::query()->whereIn('id', $ids)->orderByDesc('id')
                : TitleArtworkImporter::missingQuery($model, $only);
            $total = (clone $query)->count();
            $take = $limit > 0 ? max(0, min($total, $limit - $processed)) : $total;
            $this->info(sprintf('%s: %d need artwork%s', ucfirst($key), $total, $take < $total ? ", processing {$take}" : ''));
            if ($take === 0) {
                continue;
            }

            if ($dryRun) {
                foreach ((clone $query)->limit(min($take, 50))->get(['id', 'title', 'tmdb_id']) as $title) {
                    $this->line(sprintf('  #%d  %s  (TMDB %s)', $title->id, $title->title, $title->tmdb_id ?: '—'));
                }
                $processed += $take;

                continue;
            }

            $bar = $this->output->createProgressBar($take);
            $bar->start();
            foreach ((clone $query)->limit($take)->get() as $title) {
                $result = $importer->import($title, $only);
                $tally['logo'][$result['logo']] = ($tally['logo'][$result['logo']] ?? 0) + 1;
                $trailer = str_starts_with($result['trailers'], 'added_') ? 'added' : $result['trailers'];
                $tally['trailers'][$trailer] = ($tally['trailers'][$trailer] ?? 0) + 1;
                $processed++;
                $bar->advance();
                if ($sleepMs > 0) {
                    usleep($sleepMs * 1000);
                }
            }
            $bar->finish();
            $this->newLine();
        }

        if ($dryRun) {
            $this->comment("Dry run: {$processed} titles would be processed.");

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Done: %d titles. Logos stored: %d. Trailers added to: %d titles.',
            $processed,
            $tally['logo'][TitleLogoImporter::STORED] ?? 0,
            $tally['trailers']['added'] ?? 0,
        ));
        foreach (['logo' => 'Logo', 'trailers' => 'Trailer'] as $part => $label) {
            foreach ($tally[$part] as $status => $count) {
                if ($status !== 'skipped') {
                    $this->line(sprintf('  %s %s: %d', $label, str_replace('_', ' ', $status), $count));
                }
            }
        }

        return self::SUCCESS;
    }
}
