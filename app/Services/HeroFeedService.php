<?php

namespace App\Services;

use App\Models\HeroSlide;
use App\Models\Movie;
use App\Models\TVShow;
use App\Support\CatalogTitleKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The hero every client shows: live curated slides first (movies and TV
 * shows), then, when slides expire or there are too few, the newest and the
 * trending titles so the hero never goes stale or empty.
 *
 * Each entry is ['content' => Movie|TVShow, 'slide' => ?HeroSlide, 'source' => 'curated'|'latest'|'trending'].
 */
class HeroFeedService
{
    public const SIZE = 8;

    /** @param array<int, string> $with eager loads for both movies and shows */
    public function entries(int $size = self::SIZE, array $with = []): Collection
    {
        $entries = $this->curated($size, $with);

        if ($entries->count() < $size) {
            $entries = $entries->concat($this->fallback($size - $entries->count(), $entries, $with));
        }

        return $entries->take($size)->values();
    }

    /** @param array<int, string> $with */
    private function curated(int $size, array $with): Collection
    {
        $slides = HeroSlide::query()
            ->live()
            ->with([
                'media' => fn ($query) => $this->visible($query)->with($with),
                'tvShow' => fn ($query) => $this->visible($query)->with($with),
            ])
            ->orderBy('order')
            ->orderByDesc('id')
            ->limit($size * 3)
            ->get();

        // Series chosen through a legacy Movie mirror row resolve to the real show.
        $mirrorSlugs = $slides
            ->filter(fn (HeroSlide $slide) => ! $slide->tvShow && $slide->media && $this->isSeriesMirror($slide->media))
            ->map(fn (HeroSlide $slide) => $slide->media->slug)
            ->filter()
            ->unique()
            ->values();

        $showsBySlug = $mirrorSlugs->isEmpty()
            ? collect()
            : $this->visible(TVShow::query())->whereIn('slug', $mirrorSlugs)->with($with)->get()->keyBy('slug');

        $seen = [];

        return $slides
            ->map(function (HeroSlide $slide) use ($showsBySlug) {
                $content = $slide->tvShow;
                if (! $content && $slide->media) {
                    $content = $this->isSeriesMirror($slide->media)
                        ? $showsBySlug->get($slide->media->slug)
                        : $slide->media;
                }

                return $content ? ['content' => $content, 'slide' => $slide, 'source' => 'curated'] : null;
            })
            ->filter()
            ->filter(function (array $entry) use (&$seen) {
                $key = $this->key($entry['content']);
                if (isset($seen[$key])) {
                    return false;
                }
                $seen[$key] = true;

                return true;
            })
            ->take($size)
            ->values();
    }

    /** @param array<int, string> $with */
    private function fallback(int $needed, Collection $taken, array $with): Collection
    {
        if ($needed <= 0) {
            return collect();
        }

        $pool = $needed * 3;
        $withBackdrop = fn (Builder $query) => $query->whereNotNull('backdrop')->where('backdrop', '!=', '');

        $latest = $this->visible(Movie::query())->tap($withBackdrop)
            ->where(fn ($query) => $query->whereNull('media_type')->orWhereRaw("UPPER(media_type) NOT IN ('SERIES', 'TV_SHOW', 'TVSHOW')"))
            ->with($with)->latest('created_at')->latest('id')->limit($pool)->get()
            ->concat($this->visible(TVShow::query())->tap($withBackdrop)->with($with)->latest('created_at')->latest('id')->limit($pool)->get())
            ->sortByDesc(fn (Model $content) => $content->created_at?->getTimestamp() ?? 0)
            ->values();

        $trending = $this->visible(Movie::query())->tap($withBackdrop)
            ->where(fn ($query) => $query->whereNull('media_type')->orWhereRaw("UPPER(media_type) NOT IN ('SERIES', 'TV_SHOW', 'TVSHOW')"))
            ->with($with)->orderByDesc('trending_score')->orderByRaw('(views_count + manual_views) DESC')->limit($pool)->get()
            ->concat($this->visible(TVShow::query())->tap($withBackdrop)->with($with)->orderByDesc('trending_score')->orderByRaw('(views_count + manual_views) DESC')->limit($pool)->get())
            ->sortByDesc(fn (Model $content) => (float) ($content->trending_score ?? 0))
            ->values();

        $seen = [];
        foreach ($taken as $entry) {
            $seen[$this->key($entry['content'])] = true;
            $seen['film:'.CatalogTitleKey::base($entry['content']->title)] = true;
        }

        $picked = collect();
        $queues = ['latest' => $latest->all(), 'trending' => $trending->all()];
        $turn = 'latest';

        while ($picked->count() < $needed && ($queues['latest'] !== [] || $queues['trending'] !== [])) {
            if ($queues[$turn] === []) {
                $turn = $turn === 'latest' ? 'trending' : 'latest';
            }

            $content = array_shift($queues[$turn]);
            $key = $this->key($content);
            $film = 'film:'.CatalogTitleKey::base($content->title);

            // One translation of a film, and one entry per title, across the hero.
            if (! isset($seen[$key]) && ! isset($seen[$film])) {
                $seen[$key] = true;
                $seen[$film] = true;
                $picked->push(['content' => $content, 'slide' => null, 'source' => $turn]);
                $turn = $turn === 'latest' ? 'trending' : 'latest';
            }
        }

        return $picked;
    }

    /**
     * @template TModel of Movie|TVShow
     *
     * @param  Builder<TModel>|\Illuminate\Database\Eloquent\Relations\Relation  $query
     */
    private function visible($query)
    {
        return $query
            ->where('is_active', true)
            ->visibleOnCurrentPlatform()
            ->where(fn ($query) => $query->whereNull('content_status')->orWhere('content_status', 'published'));
    }

    private function isSeriesMirror(Movie $movie): bool
    {
        $type = strtoupper(str_replace('-', '_', (string) $movie->media_type));

        return in_array($type, ['SERIES', 'TV_SHOW', 'TVSHOW'], true);
    }

    private function key(Model $content): string
    {
        return ($content instanceof TVShow ? 'show:' : 'movie:').$content->getKey();
    }
}
