<?php

namespace App\Services;

use App\Events\EpisodePublished;
use App\Events\MoviePublished;
use App\Events\ShowPublished;
use App\Models\Episode;
use App\Models\Movie;
use App\Models\TVShow;
use App\Models\VideoSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class ContentAutoActivationService
{
    public const WAITING = 'awaiting_source';

    public static function managesInitialPublication(?Model $record): bool
    {
        return $record && ! $record->is_active && ! $record->published_at
            && $record->submission_origin === 'administrator'
            && in_array($record->publication_status, [self::WAITING, 'held'], true);
    }

    public function intentChanged(Model $record): void
    {
        if (! $record->wasChanged('publication_status') || $record->publication_status !== self::WAITING) {
            return;
        }

        $sources = $record instanceof TVShow
            ? VideoSource::query()->where('sourceable_type', Episode::class)->whereIn('sourceable_id',
                Episode::query()->select('id')->whereHas('season', fn ($q) => $q->where('tv_show_id', $record->id)))
            : $record->videoSources();

        foreach ($sources->where('is_active', true)->lazyById(100) as $source) {
            $this->sourceChanged($source);
        }
    }

    public function sourceChanged(VideoSource $source): void
    {
        if (! $this->playable($source) || ! in_array($source->sourceable_type, [Movie::class, Episode::class], true)) {
            return;
        }

        $owner = $source->sourceable;
        if ($owner?->publication_status !== self::WAITING
            && ! ($owner instanceof Episode && $owner->is_active
                && $owner->season?->tvShow?->publication_status === self::WAITING)) {
            return;
        }
        DB::afterCommit(fn () => $this->evaluate($source, true));
    }

    public function playable(VideoSource $source): bool
    {
        $meta = $source->metadata ?? [];
        if (! $source->is_active || $source->deleted_from_storage_at
            || ! $source->activationRequested() || ($meta['media_validation_status'] ?? null) === 'failed'
            || in_array($meta['fetch_status'] ?? null, ['failed', 'cancelled'], true)
            || in_array($source->health_status, ['invalid', 'unreachable', 'degraded'], true)) {
            return false;
        }

        $url = app(MediaSourceSelectionService::class)->sourceUrl($source);
        return filled($url)
            && (empty($meta['health_checked_url']) || $meta['health_checked_url'] === $url)
            && $source->verified_at && $source->health_status === 'healthy';
    }

    private function authorized(Model $record): bool
    {
        if ($record->scheduled_for?->isFuture()
            || ($record->content_status ?? 'published') !== 'published'
            || in_array($record->publish_status, ['pending_review','rejected','suspended','changes_requested'], true)) {
            return false;
        }
        if ($record->is_active) {
            return in_array($record->editorial_status, ['approved', 'not_submitted'], true)
                && ($record->submission_origin === 'administrator'
                    || ($record->editorial_status === 'approved' && $record->publication_status === 'published'));
        }
        return ! $record->published_at && $record->editorial_status === 'approved'
            && $record->publication_status === self::WAITING && $record->submission_origin === 'administrator';
    }

    public function evaluate(VideoSource $candidate, bool $apply): string
    {
        return DB::transaction(function () use ($candidate, $apply) {
            $source = VideoSource::query()->lockForUpdate()->find($candidate->id);
            if (! $source || ! $this->playable($source)) {
                return 'unverified or disabled source';
            }
            $owner = $source->sourceable;
            if (! ($owner instanceof Episode || $owner instanceof Movie)) {
                return 'unsupported owner';
            }
            $show = null;
            if ($owner instanceof Episode) {
                $show = TVShow::query()->lockForUpdate()->find($owner->season?->tv_show_id);
                if (! $show || ! $this->authorized($show)) {
                    return $show ? 'parent show '.$this->blockReason($show) : 'missing parent show';
                }
            }
            $owner = $owner->newQuery()->lockForUpdate()->find($owner->id);
            if (! $owner || ! $this->authorized($owner)) {
                return $owner ? $this->blockReason($owner) : 'missing owner';
            }
            $targets = array_filter([$owner, $show], fn ($record) => $record && ! $record->is_active);
            foreach ($targets as $record) {
                if ($apply) {
                    $this->publish($record);
                }
            }
            return $targets ? ($apply ? 'activated' : 'eligible') : 'already active';
        }, 3);
    }

    private function blockReason(Model $record): string
    {
        if ($record->published_at && ! $record->is_active) {
            return 'previously published and deactivated';
        }
        if (($record->content_status ?? 'published') !== 'published' || $record->scheduled_for?->isFuture()
            || $record->submission_origin !== 'administrator' || $record->publication_status === 'held'
            || ! in_array($record->editorial_status, ['approved', 'not_submitted'], true)
            || in_array($record->publish_status, ['pending_review', 'rejected', 'suspended', 'changes_requested'], true)) {
            return 'administrative or editorial restriction';
        }
        return 'first-publication intent unknown';
    }

    private function publish(Model $record): void
    {
        $values = ['is_active' => true, 'processing_status' => 'ready',
            'publication_status' => 'published', 'published_at' => now()];
        if (! $record instanceof Episode) {
            $values['publish_status'] = 'published';
        }
        $record->forceFill($values)->save();
        $event = match (true) {
            $record instanceof Movie => new MoviePublished($record),
            $record instanceof Episode => new EpisodePublished($record),
            default => new ShowPublished($record),
        };
        DB::afterCommit(fn () => event($event));
    }
}
