<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Backfill title logos (transparent wordmarks) from TMDB into the public
 * storage target used for posters and backdrops. Fill-only: a logo staff
 * uploaded is never replaced; logos still pointing at TMDB are copied over.
 */
class SyncCatalogLogos extends Command
{
    protected $signature = 'catalog:sync-logos
        {--type=all : movies, shows or all}
        {--limit=500 : Maximum titles to look up in this run}
        {--sleep=120 : Milliseconds between TMDB requests}';

    protected $description = 'Import missing title logos from TMDB into catalogue storage';

    public function handle(): int
    {
        // Kept for existing scripts; catalog:import-artwork does the work.
        return $this->call('catalog:import-artwork', [
            '--type' => (string) $this->option('type'),
            '--only' => 'logos',
            '--limit' => max(1, (int) $this->option('limit')),
            '--sleep' => max(0, (int) $this->option('sleep')),
        ]);
    }
}
