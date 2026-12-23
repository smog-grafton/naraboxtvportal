<?php

namespace App\Services\ContentCreation;

use App\Models\ContentEnrichment;
use App\Models\Movie;
use App\Models\TVShow;
use App\Models\VideoSource;

final class TitleCreationResult
{
    public function __construct(
        public readonly Movie|TVShow $title,
        public readonly ?VideoSource $source = null,
        public readonly ?ContentEnrichment $enrichment = null,
    ) {}
}
