<?php

namespace App\Services;

use App\Models\Movie;
use App\Models\TVShow;

class CatalogMetadataPresenter
{
    /** Logos may be stored as TMDB URLs, TMDB paths or local storage paths. */
    public static function logoUrl(?string $logo): ?string
    {
        $value = trim((string) $logo);
        if ($value === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $value)) {
            return $value;
        }
        if (str_starts_with($value, '/') && preg_match('#^/[A-Za-z0-9_-]+\.(png|svg|webp)$#', $value)) {
            return 'https://image.tmdb.org/t/p/w500'.$value;
        }

        return app(\App\Services\Storage\LaravelAssetUrlResolver::class)->publicUrl($value);
    }

    /** @return array<string, mixed> */
    public function for(Movie|TVShow $content): array
    {
        return [
            'metadata_source' => $content->metadata_source ?: ($content->tmdb_id ? 'tmdb' : 'manual'),
            // Maturity certificate (TMDB imports store the US rating); the TV player shows it at playback start.
            'certificate' => $content->certificate ?: null,
            // Transparent title wordmark and an optional short muted preview for TV heroes.
            'logo' => self::logoUrl($content->logo),
            'preview_url' => $content->preview_url ?: null,
            'release_year' => $content->release_date ? (int) $content->release_date->format('Y') : null,
            'origin_country_code' => $content->origin_country_code,
            'origin_country' => $content->originCountry ? [
                'code' => $content->originCountry->code,
                'name' => $content->originCountry->name,
            ] : null,
            'production_country_codes' => $content->production_country_codes ?? [],
            'production_companies' => $content->productionCompanies->map(fn ($company) => [
                'id' => $company->id,
                'name' => $company->name,
                'slug' => $company->slug,
                'logo' => $company->logo,
                'country_code' => $company->country_code,
            ])->values()->all(),
            'catalog_collections' => $content->catalogCollections->map(fn ($collection) => [
                'id' => $collection->id,
                'name' => $collection->name,
                'slug' => $collection->slug,
            ])->values()->all(),
            'original_language' => $content->original_language,
            'language' => $content->language,
            'ios_eligible' => $content->ios_eligibility === 'approved',
        ];
    }
}
