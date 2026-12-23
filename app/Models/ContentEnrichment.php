<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Visible, retryable status for heavy TMDB enrichment that runs after a
 * title is committed (cast portraits, crew, trailers, seasons, episodes).
 */
class ContentEnrichment extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'enrichable_type',
        'enrichable_id',
        'provider',
        'tmdb_id',
        'status',
        'attempts',
        'last_error',
        'options',
        'summary',
        'queued_at',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'tmdb_id' => 'integer',
            'attempts' => 'integer',
            'options' => 'array',
            'summary' => 'array',
            'queued_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function enrichable(): MorphTo
    {
        return $this->morphTo();
    }
}
