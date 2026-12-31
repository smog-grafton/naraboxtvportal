<?php

namespace App\Models;

use App\Models\Concerns\AuditsOperationalChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * The logo intro the website plays before a film or episode starts. An intro
 * with dates plays inside them; the one without dates plays the rest of the year.
 */
class PlayerIntro extends Model
{
    use AuditsOperationalChanges;

    /** Dates in the admin panel are entered and shown in this time zone. */
    public const TIMEZONE = 'Africa/Kampala';

    /** Intros whose video files ship with the website. */
    public const BUILT_IN = [
        'standard' => 'NaraBox TV intro (standard)',
        'new_year_2027' => 'Happy New Year 2027',
    ];

    protected $fillable = [
        'name', 'built_in', 'video_path', 'video_path_small',
        'starts_at', 'ends_at', 'is_active', 'revision', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (PlayerIntro $intro): void {
            if ($intro->starts_at && $intro->ends_at && $intro->ends_at->lessThanOrEqualTo($intro->starts_at)) {
                throw ValidationException::withMessages(['ends_at' => 'The end time must be after the start time.']);
            }
            // One source of video per intro.
            if ($intro->built_in) {
                $intro->video_path = null;
                $intro->video_path_small = null;
            } elseif (! $intro->video_path) {
                throw ValidationException::withMessages(['video_path' => 'Choose a ready-made intro or upload a video.']);
            }
        });
    }

    /**
     * Switched on and not over yet, most specific first: a dated intro beats the
     * undated one, and of two dated intros the one that started last wins. The
     * first of these whose dates include this moment is the one that plays.
     */
    public function scopeLineup(Builder $query): Builder
    {
        return $query
            ->where('is_active', true)
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->orderByRaw('CASE WHEN starts_at IS NULL AND ends_at IS NULL THEN 1 ELSE 0 END')
            ->orderByRaw('CASE WHEN starts_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('starts_at')
            ->orderByDesc('id');
    }

    public static function playing(): ?self
    {
        return static::query()->lineup()->get()->first(fn (PlayerIntro $intro) => $intro->hasStarted());
    }

    public function hasStarted(): bool
    {
        return $this->starts_at === null || ! $this->starts_at->isFuture();
    }

    public function hasEnded(): bool
    {
        return $this->ends_at !== null && ! $this->ends_at->isFuture();
    }
}
