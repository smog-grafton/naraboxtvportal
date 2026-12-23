<?php

namespace App\Services\ContentCreation;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/** The same media kind + TMDB ID + VJ already exists. */
class DuplicateTitleException extends RuntimeException
{
    public function __construct(public readonly Model $existing)
    {
        parent::__construct('This TMDB title already exists for this VJ.');
    }
}
