<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Models\Movie;
use App\Models\TVShow;
use App\Models\VJ;
use App\Services\Catalog\ShowFreshness;
use App\Services\CatalogMetadataPresenter;
use App\Services\Media\PlaybackUrlResolver;
use App\Services\Search\CatalogSearch;
use App\Services\Search\SearchInterestService;
use App\Services\Search\TitleDictionary;
use App\Services\Storage\LaravelAssetUrlResolver;
use App\Support\EditorialArticlePresenter;
use App\Support\LegacyCdnUrlResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * @group Search
 *
 * Global search. Query: q. Returns archives (movies/TV), people (VJs), intel (articles).
 */
class SearchController extends Controller
{
    public function __construct(
        private readonly EditorialArticlePresenter $presenter,
        private readonly CatalogSearch $catalogue,
        private readonly TitleDictionary $dictionary,
        private readonly SearchInterestService $interest,
    ) {}

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }

    /**
     * “warmachine” matches “War Machine”; also keeps normal substring search.
     *
     * @param  callable(Builder, string, ?string): void  $textFields  ($q, $likeRaw, $likeCompact) adds title/description (and compact) clauses
     */
    private function applyBroadTextFilter(Builder $builder, string $query, callable $textFields): void
    {
        $raw = trim($query);
        if ($raw === '') {
            return;
        }

        $likeRaw = '%'.$this->escapeLike($raw).'%';

        $compact = mb_strtolower(preg_replace('/[\s\-\x{00A0}_\.]+/u', '', $raw), 'UTF-8');
        $compact = preg_replace('/[^\p{L}\p{N}]/u', '', $compact ?? '') ?? '';
        $likeCompact = (mb_strlen($compact, 'UTF-8') >= 2) ? '%'.$this->escapeLike($compact).'%' : null;

        $tokens = array_values(array_filter(
            preg_split('/\s+/u', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [],
            static fn ($t) => mb_strlen((string) $t, 'UTF-8') >= 2
        ));
        $stopWords = ['a', 'an', 'and', 'by', 'for', 'in', 'of', 'on', 'the', 'to', 'vj'];
        $candidateTokens = array_values(array_filter(
            $tokens,
            static fn ($token): bool => ! in_array(mb_strtolower((string) $token, 'UTF-8'), $stopWords, true)
        ));
        if ($candidateTokens === []) {
            $candidateTokens = $tokens;
        }

        $builder->where(function (Builder $outer) use ($likeRaw, $likeCompact, $tokens, $candidateTokens, $textFields) {
            $outer->where(function (Builder $w) use ($likeRaw, $likeCompact, $textFields) {
                $textFields($w, $likeRaw, $likeCompact);
            });

            if (count($tokens) >= 2) {
                $outer->orWhere(function (Builder $andTokens) use ($tokens, $textFields) {
                    foreach ($tokens as $tok) {
                        $lt = '%'.$this->escapeLike((string) $tok).'%';
                        $andTokens->where(function (Builder $one) use ($lt, $textFields) {
                            $textFields($one, $lt, null);
                        });
                    }
                });
            }

            // A bounded any-token candidate pass lets the in-memory scorer
            // recover a title when one word was mistyped ("motro city").
            // The strict score still keeps exact and prefix matches first.
            if ($candidateTokens !== []) {
                $outer->orWhere(function (Builder $anyToken) use ($candidateTokens, $textFields) {
                    foreach ($candidateTokens as $tok) {
                        $lt = '%'.$this->escapeLike((string) $tok).'%';
                        $anyToken->orWhere(function (Builder $one) use ($lt, $textFields) {
                            $textFields($one, $lt, null);
                        });
                    }
                });
            }
        });
    }

    /**
     * Search. Query: q (required), related (optional boolean).
     *
     * Response: data.archives, data.people, data.intel, data.related and
     * meta.match: "exact", "close" (a spelling was guessed, see
     * meta.did_you_mean) or "none".
     */
    public function search(Request $request)
    {
        $query = Str::limit(trim((string) $request->query('q', '')), 120, '');

        if ($query === '') {
            return response()->json([
                'data' => [
                    'archives' => [],
                    'people' => [],
                    'intel' => [],
                    'related' => null,
                ],
                'meta' => ['query' => '', 'match' => 'none', 'did_you_mean' => null],
            ]);
        }

        $user = $request->user('sanctum') ?? $request->user();
        $found = $this->catalogue->search($query, $user);
        $archives = $this->presentTitles($found['titles']);

        // Offer something to watch next to a short list of results. Clients can
        // also ask for it outright with related=1.
        $related = null;
        if ($request->boolean('related', $archives->count() < 6)) {
            $suggestions = $this->catalogue->related($found['titles'], $user);
            $related = [
                'heading' => $suggestions['heading'],
                'archives' => $this->presentTitles($suggestions['titles'])->all(),
            ];
        }

        $normVjName = "REPLACE(REPLACE(REPLACE(LOWER(COALESCE(name,'')), ' ', ''), '-', ''), '_', '')";
        $normVjBio = "REPLACE(REPLACE(REPLACE(LOWER(COALESCE(bio,'')), ' ', ''), '-', ''), '_', '')";

        // Names that sound right come first ("vj juniour"), then VJs who mention the words.
        $vjOrder = array_flip(array_column($this->dictionary->matchVjs($query), 'id'));

        $people = VJ::where('is_active', true)
            ->where(function (Builder $q) use ($query, $normVjName, $normVjBio, $vjOrder) {
                $q->whereIn('id', array_keys($vjOrder));
                $q->orWhere(function (Builder $q) use ($query, $normVjName, $normVjBio) {
                    $this->applyBroadTextFilter($q, $query, function (Builder $w, string $likeRaw, ?string $likeCompact) use ($normVjName, $normVjBio) {
                        $w->where('name', 'like', $likeRaw)
                            ->orWhere('bio', 'like', $likeRaw);
                        if ($likeCompact !== null) {
                            $w->orWhereRaw("{$normVjName} LIKE ?", [$likeCompact])
                                ->orWhereRaw("{$normVjBio} LIKE ?", [$likeCompact]);
                        }
                    });
                });
                $likeRaw = '%'.$this->escapeLike(trim($query)).'%';
                $q->orWhereHas('genres', function (Builder $gq) use ($likeRaw) {
                    $gq->where('name', 'like', $likeRaw);
                });
            })
            ->with('genres')
            ->when($vjOrder !== [], fn (Builder $q) => $q->orderByRaw('id IN ('.implode(',', array_keys($vjOrder)).') DESC'))
            ->orderByDesc('translated_count')
            ->limit(18)
            ->get()
            ->sortBy(fn (VJ $vj): int => $vjOrder[$vj->id] ?? PHP_INT_MAX)
            ->values()
            ->map(function ($vj) {
                return [
                    'id' => (string) $vj->id,
                    'search_selection_type' => 'vj',
                    'search_selection_token' => $this->interest->token('vj', $vj->id),
                    'name' => $vj->name,
                    'image' => $this->imageUrl($vj->image),
                    'banner' => $this->imageUrl($vj->banner),
                    'rating' => (float) $vj->rating,
                    'specialty' => $vj->genres->pluck('name')->toArray(),
                    'bio' => $vj->bio,
                    'translatedCount' => $vj->translated_count,
                ];
            });

        $normArtTitle = "REPLACE(REPLACE(REPLACE(LOWER(COALESCE(title,'')), ' ', ''), '-', ''), '_', '')";
        $normArtExcerpt = "REPLACE(REPLACE(REPLACE(LOWER(COALESCE(excerpt,'')), ' ', ''), '-', ''), '_', '')";

        $intel = Article::where('is_published', true)
            ->where(function (Builder $q) use ($query, $normArtTitle, $normArtExcerpt) {
                $this->applyBroadTextFilter($q, $query, function (Builder $w, string $likeRaw, ?string $likeCompact) use ($normArtTitle, $normArtExcerpt) {
                    $w->where('title', 'like', $likeRaw)
                        ->orWhere('excerpt', 'like', $likeRaw)
                        ->orWhere('category', 'like', $likeRaw);
                    if ($likeCompact !== null) {
                        $w->orWhereRaw("{$normArtTitle} LIKE ?", [$likeCompact])
                            ->orWhereRaw("{$normArtExcerpt} LIKE ?", [$likeCompact]);
                    }
                });
            })
            ->with(['primaryCategory', 'authorUser', 'tags'])
            ->limit(18)
            ->get()
            ->map(fn (Article $article) => $this->presenter->summary($article));

        return response()->json([
            'data' => [
                'archives' => $archives->all(),
                'people' => $people->all(),
                'intel' => $intel->values()->all(),
                'related' => $related,
            ],
            'meta' => [
                'query' => $query,
                'match' => $found['match'],
                'did_you_mean' => $found['did_you_mean'],
            ],
        ]);
    }

    /**
     * @param  Collection<int, Movie|TVShow>  $titles
     * @return Collection<int, array<string, mixed>>
     */
    private function presentTitles(Collection $titles): Collection
    {
        // Series say what is new ("New Season 3", "2 New Episodes").
        $freshness = app(ShowFreshness::class);
        $freshness->prime($titles->whereInstanceOf(TVShow::class)->pluck('id'));

        return $titles->map(function (Movie|TVShow $title) use ($freshness): array {
            $isShow = $title instanceof TVShow;
            $type = $isShow ? 'tv_show' : 'movie';
            $mediaType = $isShow ? 'TV_SHOW' : $title->media_type;
            $item = [
                'id' => (string) $title->id,
                'search_selection_type' => $type,
                'search_selection_token' => $this->interest->token($type, $title->id),
                'slug' => $title->slug,
                'title' => $title->title,
                'description' => $title->description,
                'thumbnail' => $this->imageUrl($title->thumbnail),
                'backdrop' => $this->imageUrl($title->backdrop),
                'logo' => CatalogMetadataPresenter::logoUrl($title->logo),
                'rating' => (float) $title->rating,
                'certificate' => $title->certificate ?: null,
                'releaseDate' => $title->release_date?->format('Y-m-d'),
                'release_year' => $title->release_date ? (int) $title->release_date->format('Y') : null,
                'category' => $title->category->name ?? '',
                'mediaType' => $mediaType,
                'media_type' => $mediaType === 'SERIES' ? 'TV_SHOW' : $mediaType,
                'vj' => $title->vj?->name,
                'genre' => $title->genres->pluck('name')->toArray(),
                'trendingScore' => $title->trending_score,
                'is_free' => (bool) $title->is_free,
                'accessType' => $title->is_free ? 'FREE' : $title->access_type,
                // Playback always goes through the entitlement checks; only a
                // free film's address may appear in a public response.
                'videoUrl' => ! $isShow && $title->is_free
                    ? app(PlaybackUrlResolver::class)->resolve(app(LegacyCdnUrlResolver::class)->resolve($title->video_url))
                    : null,
                'duration' => $title->duration,
                'metadata_source' => $title->metadata_source ?: ($title->tmdb_id ? 'tmdb' : 'manual'),
                'origin_country' => $title->originCountry ? ['code' => $title->originCountry->code, 'name' => $title->originCountry->name] : null,
                'production_companies' => $title->productionCompanies->map(fn ($company) => ['id' => $company->id, 'name' => $company->name, 'slug' => $company->slug])->values(),
                'catalog_collections' => $title->catalogCollections->map(fn ($collection) => ['id' => $collection->id, 'name' => $collection->name, 'slug' => $collection->slug])->values(),
                'ios_eligible' => $title->ios_eligibility === 'approved',
            ];
            if ($isShow) {
                $item['freshness'] = $freshness->for((int) $title->id);
            }

            return $item;
        })->values();
    }

    private function imageUrl(?string $path): ?string
    {
        return empty($path) ? null : app(LaravelAssetUrlResolver::class)->publicUrl($path);
    }
}
