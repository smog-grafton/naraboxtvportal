<?php

namespace App\Services\ContentCreation;

use App\Models\Movie;
use App\Models\Season;
use App\Models\TVShow;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resolve the legacy `movies` row (media_type = SERIES) that seasons still
 * reference through seasons.media_id.
 *
 * Historically this was looked up by title alone, so two VJ translations of
 * the same show could share (and collide on) one placeholder. Resolution now
 * uses the show's actual season linkage first, then the slug mirror the
 * public APIs use, then title — always within the same VJ identity and never
 * a placeholder already linked to another show. Existing rows are never
 * deleted, merged or repriced.
 */
class LegacySeriesPlaceholder
{
    public function forShow(TVShow $show, bool $create = true): ?Movie
    {
        $linkedId = Season::query()
            ->where('tv_show_id', $show->id)
            ->whereNotNull('media_id')
            ->orderBy('number')
            ->value('media_id');
        if ($linkedId && ($linked = Movie::query()->where('media_type', 'SERIES')->find($linkedId))) {
            return $linked;
        }

        foreach ([
            fn (Builder $query) => $query->where('slug', $show->slug),
            fn (Builder $query) => $query->where('title', $show->title),
        ] as $match) {
            $candidates = Movie::query()
                ->where('media_type', 'SERIES')
                ->when($show->vj_id, fn ($query) => $query->where('vj_id', $show->vj_id), fn ($query) => $query->whereNull('vj_id'))
                ->tap($match)
                ->orderBy('id')
                ->get();
            foreach ($candidates as $candidate) {
                if (! $this->linkedToAnotherShow($candidate, $show)) {
                    return $candidate;
                }
            }
        }

        if (! $create) {
            return null;
        }

        // The hero/player APIs map a mirror to its show by slug, so keep the
        // show's slug when it is free in `movies`.
        $slug = Movie::query()->where('slug', $show->slug)->exists()
            ? $this->uniqueMovieSlug($show->slug.'-series')
            : $show->slug;

        $placeholder = new Movie;
        $placeholder->forceFill([
            'title' => $show->title,
            'slug' => $slug,
            'description' => (string) ($show->description ?? ''),
            'thumbnail' => $show->thumbnail,
            'backdrop' => $show->backdrop,
            'rating' => $show->rating ?? 0,
            'release_date' => $show->release_date,
            'category_id' => $show->category_id,
            'vj_id' => $show->vj_id,
            'media_type' => 'SERIES',
            'is_free' => (bool) $show->is_free,
            'is_premium' => (bool) $show->is_premium,
            'price_rent' => $show->price_rent,
            'price_buy' => $show->price_buy,
            'is_active' => (bool) $show->is_active,
            'content_status' => $show->content_status ?? 'published',
            'metadata_source' => $show->metadata_source ?? 'tmdb',
        ])->save();

        return $placeholder;
    }

    private function linkedToAnotherShow(Movie $placeholder, TVShow $show): bool
    {
        return Season::query()
            ->where('media_id', $placeholder->id)
            ->whereNotNull('tv_show_id')
            ->where('tv_show_id', '!=', $show->id)
            ->exists();
    }

    private function uniqueMovieSlug(string $base): string
    {
        $slug = $base;
        $n = 1;
        while (Movie::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$n++;
        }

        return $slug;
    }
}
