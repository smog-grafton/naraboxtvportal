<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reusable, allowlisted set of creation defaults owned by one VJ.
 *
 * Templates are only read when a new title is being created. Titles keep
 * their own values (and a small source-defaults snapshot), so editing or
 * archiving a template never changes existing titles or jobs.
 */
class ContentTemplate extends Model
{
    public const SCOPE_MOVIE = 'movie';

    public const SCOPE_TV = 'tv';

    public const SCOPE_BOTH = 'both';

    public const SCOPES = [
        self::SCOPE_MOVIE => 'Movies',
        self::SCOPE_TV => 'TV Shows',
        self::SCOPE_BOTH => 'Movies & TV Shows',
    ];

    protected $fillable = [
        'vj_id',
        'name',
        'scope',
        'settings',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'is_default' => 'boolean',
            'default_set_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    public function vj(): BelongsTo
    {
        return $this->belongsTo(VJ::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    /** Templates usable for a media kind: an exact scope or "both". */
    public function scopeForKind(Builder $query, string $kind): Builder
    {
        return $query->whereIn('scope', [self::kindScope($kind), self::SCOPE_BOTH]);
    }

    public function supportsKind(string $kind): bool
    {
        return in_array($this->scope, [self::kindScope($kind), self::SCOPE_BOTH], true);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public static function kindScope(string $kind): string
    {
        return $kind === 'tv' ? self::SCOPE_TV : self::SCOPE_MOVIE;
    }
}
