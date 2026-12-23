<?php

namespace App\Models;

use App\Models\Concerns\FilterableByCountry;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Str;

class TVShow extends Model
{
    use FilterableByCountry;
    use HasFactory;

    protected $table = 'tv_shows';

    protected $fillable = [
        'logo',
        'preview_url',
        'title',
        'slug',
        'description',
        'thumbnail',
        'backdrop',
        'rating',
        'release_date',
        'category_id',
        'vj_id',
        'duration',
        'trending_score',
        'is_free',
        'is_premium',
        'price_rent',
        'price_buy',
        'certificate',
        'country',
        'original_language',
        'language',
        'is_featured',
        'featured_order',
        'download_enabled',
        'is_active',
        // Platform content lifecycle
        'content_status',
        // TMDB fields
        'tmdb_id',
        'imdb_id',
        'original_title',
        'tagline',
        'status',
        'homepage',
        'popularity',
        'vote_count',
        'number_of_seasons',
        'number_of_episodes',
        'networks',
        'production_companies',
        'production_countries',
        'metadata_source',
        'origin_country_code',
        'production_country_codes',
        'ios_eligibility',
        // Creator ownership
        'media_library_id',
        'cdn_asset_id',
        'publish_status',
        'submitted_by',
        'creator_application_id',
        'submission_origin',
        'processing_status',
        'editorial_status',
        'publication_status',
        'monetization_status',
        'submitted_for_review_at',
        'approved_by',
        'approved_at',
        'published_by',
        'published_at',
        'scheduled_for',
        'moderation_notes',
        'short_description',
        'director',
        'translation_language',
        'trailer_url',
        'tags',
        'seo_title',
        'seo_description',
        'ownership_declaration_accepted_at',
    ];

    protected function casts(): array
    {
        return [
            'release_date' => 'date',
            'rating' => 'decimal:1',
            'price_rent' => 'decimal:2',
            'price_buy' => 'decimal:2',
            'is_free' => 'boolean',
            'is_premium' => 'boolean',
            'is_featured' => 'boolean',
            'download_enabled' => 'boolean',
            'is_active' => 'boolean',
            'content_status' => 'string',
            'popularity' => 'decimal:2',
            'vote_count' => 'integer',
            'number_of_seasons' => 'integer',
            'number_of_episodes' => 'integer',
            'networks' => 'array',
            'production_companies' => 'array',
            'production_countries' => 'array',
            'production_country_codes' => 'array',
            'submitted_for_review_at' => 'datetime',
            'approved_at' => 'datetime',
            'published_at' => 'datetime',
            'scheduled_for' => 'datetime',
            'tags' => 'array',
            'ownership_declaration_accepted_at' => 'datetime',
            'source_defaults' => 'array',
        ];
    }

    public function isDmcaRemoved(): bool
    {
        return $this->content_status === 'dmca_removed';
    }

    public function scopePubliclyVisible(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereIn('content_status', ['published']);
    }

    public function scopeVisibleOnCurrentPlatform(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return app(\App\Services\CatalogVisibilityService::class)->apply($query);
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($tvShow) {
            if (empty($tvShow->slug)) {
                $tvShow->slug = static::uniqueSlugFor((string) $tvShow->title, $tvShow->vj_id ? (int) $tvShow->vj_id : null);
            }
        });
    }

    /**
     * The first translation keeps the plain title slug (the historical
     * behaviour). Another VJ's translation of the same show gets the VJ slug
     * appended, then a numeric suffix if that is still taken, so two
     * translations can never collide on the unique slug index.
     */
    public static function uniqueSlugFor(string $title, ?int $vjId, ?int $ignoreId = null): string
    {
        $base = Str::slug($title) ?: 'tv-show';
        $taken = fn (string $slug): bool => static::query()
            ->where('slug', $slug)
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if (! $taken($base)) {
            return $base;
        }

        if ($vjId) {
            $vjSlug = VJ::query()->whereKey($vjId)->value('slug');
            $base .= '-'.($vjSlug ?: 'vj-'.$vjId);
            if (! $taken($base)) {
                return $base;
            }
        }

        $n = 1;
        while ($taken($base.'-'.$n)) {
            $n++;
        }

        return $base.'-'.$n;
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function originCountry(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'origin_country_code', 'code');
    }

    public function productionCompanies(): MorphToMany
    {
        return $this->morphToMany(ProductionCompany::class, 'content', 'production_companyables')->withTimestamps();
    }

    public function catalogCollections(): MorphToMany
    {
        return $this->morphToMany(CatalogCollection::class, 'collectable', 'catalog_collectionables')->withTimestamps();
    }

    /** Multiple categories (e.g. Drama + VJ Translated) */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'category_tv_show', 'tv_show_id', 'category_id')->withTimestamps();
    }

    public function vj(): BelongsTo
    {
        return $this->belongsTo(VJ::class);
    }

    public function contentTemplate(): BelongsTo
    {
        return $this->belongsTo(ContentTemplate::class);
    }

    public function enrichment(): \Illuminate\Database\Eloquent\Relations\MorphOne
    {
        return $this->morphOne(ContentEnrichment::class, 'enrichable');
    }

    public function mediaLibrary(): BelongsTo
    {
        return $this->belongsTo(MediaLibrary::class);
    }

    public function submittingUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function creatorApplication(): BelongsTo
    {
        return $this->belongsTo(CreatorApplication::class);
    }

    public function creatorSubmissions(): MorphMany
    {
        return $this->morphMany(CreatorContentSubmission::class, 'content');
    }

    public function creatorReviews(): MorphMany
    {
        return $this->morphMany(CreatorContentReview::class, 'content');
    }

    public function monetizationSetting()
    {
        return $this->morphOne(CreatorMonetizationSetting::class, 'content');
    }

    public function genres(): BelongsToMany
    {
        return $this->belongsToMany(Genre::class, 'tv_show_genre', 'tv_show_id', 'genre_id');
    }

    public function actors(): BelongsToMany
    {
        return $this->belongsToMany(Actor::class, 'tv_show_actor', 'tv_show_id', 'actor_id')
            ->withPivot('role', 'order')
            ->orderByPivot('order');
    }

    public function seasons(): HasMany
    {
        return $this->hasMany(Season::class, 'tv_show_id')->orderBy('number');
    }

    public function comments(): MorphMany
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    public function rentals(): MorphMany
    {
        return $this->morphMany(Rental::class, 'rentable');
    }

    public function purchases(): MorphMany
    {
        return $this->morphMany(Purchase::class, 'purchasable');
    }

    public function videoSources(): MorphMany
    {
        return $this->morphMany(VideoSource::class, 'sourceable');
    }

    public function downloadSources(): MorphMany
    {
        return $this->morphMany(DownloadSource::class, 'downloadable');
    }

    public function heroSlide()
    {
        return $this->hasOne(HeroSlide::class, 'tv_show_id');
    }

    public function trailers(): MorphMany
    {
        return $this->morphMany(Trailer::class, 'trailerable');
    }

    public function keywords(): MorphMany
    {
        return $this->morphMany(Keyword::class, 'keywordable');
    }

    public function crew(): MorphMany
    {
        return $this->morphMany(Crew::class, 'crewable');
    }

    public function subtitles(): MorphMany
    {
        return $this->morphMany(Subtitle::class, 'subtitleable');
    }

    public function playbackMarkers(): MorphMany
    {
        return $this->morphMany(PlaybackMarker::class, 'markerable');
    }

    public function dmcaNotices(): HasMany
    {
        return $this->hasMany(DmcaNotice::class, 'content_id')->where('content_type', 'TV_SHOW');
    }
}
