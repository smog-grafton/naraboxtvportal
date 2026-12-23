<?php

namespace App\Console\Commands;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\VideoSource;
use App\Services\ContentAutoActivationService;
use Illuminate\Console\Command;

class ReconcileContentActivation extends Command
{
    protected $signature = 'content:reconcile-activation {--dry-run} {--apply}
        {--movie=} {--episode=} {--show=} {--after=0 : Exclusive source ID cursor} {--limit=100}';

    protected $description = 'Evaluate publication intent and playable sources in source ID order';

    public function handle(ContentAutoActivationService $activation): int
    {
        $filters = collect(['movie', 'episode', 'show'])->filter(fn ($key) => $this->option($key) !== null);
        if ($filters->count() > 1 || ($this->option('apply') && $this->option('dry-run'))) {
            $this->error('Choose one target and one execution mode.');
            return self::INVALID;
        }
        $query = VideoSource::query()->whereIn('sourceable_type', [Movie::class, Episode::class]);
        foreach ($filters as $key) {
            $id = filter_var($this->option($key), FILTER_VALIDATE_INT);
            if (! $id || $id < 1) {
                return self::INVALID;
            }
            $query->where('sourceable_type', $key === 'movie' ? Movie::class : Episode::class);
            if ($key === 'show') {
                $query->whereIn('sourceable_id', Episode::query()->select('id')
                    ->whereHas('season', fn ($q) => $q->where('tv_show_id', $id)));
            } else {
                $query->where('sourceable_id', $id);
            }
        }
        $rows = $query->where('id', '>', (int) $this->option('after'))->orderBy('id')
            ->limit(max(1, min(1000, (int) $this->option('limit'))))->get();
        foreach ($rows as $source) {
            $this->line(sprintf('%d %s %d %s', $source->id, class_basename($source->sourceable_type),
                $source->sourceable_id, $activation->evaluate($source, (bool) $this->option('apply'))));
        }
        $this->info('Inspected '.$rows->count().' sources. Last source ID: '.($rows->last()?->id ?? 'none'));
        return self::SUCCESS;
    }
}
