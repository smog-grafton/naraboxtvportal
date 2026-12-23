<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One curated hero entry: a movie (media_id) or a TV show (tv_show_id).
 * Slides are featured for FEATURE_DAYS unless an editor sets another end time;
 * once expired, clients fill the hero with the latest and trending titles.
 */
class HeroSlide extends Model
{
    public const FEATURE_DAYS = 3;

    protected $fillable = [
        'media_id',
        'tv_show_id',
        'order',
        'is_active',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (HeroSlide $slide) {
            if ($slide->expires_at === null) {
                $slide->expires_at = now()->addDays(self::FEATURE_DAYS);
            }
        });

        // A slide features one title: a show slide never keeps a movie link.
        static::saving(function (HeroSlide $slide) {
            if ($slide->tv_show_id) {
                $slide->media_id = null;
            }
        });
    }

    public function movie(): BelongsTo
    {
        return $this->belongsTo(Movie::class, 'media_id');
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(Movie::class, 'media_id');
    }

    public function tvShow(): BelongsTo
    {
        return $this->belongsTo(TVShow::class, 'tv_show_id');
    }

    /** Active slides whose feature window is still open. */
    public function scopeLive(Builder $query): Builder
    {
        return $query
            ->where('is_active', true)
            ->where(fn (Builder $query) => $query
                ->where('expires_at', '>', now())
                ->orWhere(fn (Builder $query) => $query
                    ->whereNull('expires_at')
                    ->where('created_at', '>', now()->subDays(self::FEATURE_DAYS))));
    }

    public function isExpired(): bool
    {
        $endsAt = $this->expires_at ?? $this->created_at?->copy()->addDays(self::FEATURE_DAYS);

        return $endsAt !== null && $endsAt->isPast();
    }

    public function isShowSlide(): bool
    {
        return (bool) $this->tv_show_id;
    }
}
