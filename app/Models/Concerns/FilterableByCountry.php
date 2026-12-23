<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Adds a `country()` query scope shared by Movie and TVShow. Country data is
 * inconsistent in production (freeform `country` string plus a raw
 * `production_countries` JSON/longtext column), so matching is centralized
 * here against the canonical alias list in config/countries.php rather than
 * scattered across controllers or the frontend.
 */
trait FilterableByCountry
{
    protected static function bootFilterableByCountry(): void
    {
        static::addGlobalScope('catalogue_platform', function (Builder $query): void {
            // Covers relation loads and detail endpoints as well as list scopes.
            // Admin pages and background workers have no API request context.
            if (request()->is('api/*') && ! request()->is('api/v1/creator/*', 'api/v1/partner/*')) {
                app(\App\Services\CatalogVisibilityService::class)->apply($query);
            }
        });
    }

    public function scopeUgandanContent(Builder $query): Builder
    {
        $origin = $query->getModel()->qualifyColumn('origin_country_code');
        $country = $query->getModel()->qualifyColumn('country');
        $production = $query->getModel()->qualifyColumn('production_countries');
        $codes = $query->getModel()->qualifyColumn('production_country_codes');

        return $query->where(function (Builder $q) use ($origin, $country, $production, $codes): void {
            $q->whereRaw("LOWER(TRIM({$origin})) IN ('ug', 'uga', 'uganda')")
                ->orWhere(function (Builder $legacy) use ($origin, $country, $production, $codes): void {
                    $legacy->whereRaw("COALESCE(TRIM({$origin}), '') = ''")
                        ->where(function (Builder $fallback) use ($country, $production, $codes): void {
                            $fallback->whereRaw("LOWER(TRIM({$country})) IN ('ug', 'uga', 'uganda')")
                                ->orWhere(function (Builder $json) use ($country, $production, $codes): void {
                                    $json->whereRaw("COALESCE(TRIM({$country}), '') = ''")
                                        ->where(function (Builder $values) use ($production, $codes): void {
                                            foreach ([$production, $codes] as $column) {
                                                foreach (['ug', 'uga', 'uganda'] as $value) {
                                                    $values->orWhereRaw("LOWER({$column}) LIKE ?", ['%"'.$value.'"%']);
                                                }
                                            }
                                        });
                                });
                        });
                });
        });
    }

    public function isUgandanContent(): bool
    {
        foreach (['origin_country_code', 'country'] as $field) {
            $value = strtolower(trim((string) $this->getAttribute($field)));
            if ($value !== '') {
                return in_array($value, ['ug', 'uga', 'uganda'], true);
            }
        }
        foreach (['production_countries', 'production_country_codes'] as $field) {
            $values = $this->getAttribute($field);
            $values = is_string($values) ? json_decode($values, true) : $values;
            foreach ((array) $values as $value) {
                foreach (is_array($value) ? $value : [$value] as $part) {
                    if (is_string($part) && in_array(strtolower(trim($part)), ['ug', 'uga', 'uganda'], true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    public function scopeCountry(Builder $query, string $key): Builder
    {
        if ($key === 'uganda') {
            return $this->scopeUgandanContent($query);
        }
        $entry = config('countries.'.$key);

        if (! $entry || empty($entry['match'])) {
            // Unknown country key: no results rather than an error or an
            // accidentally-unfiltered query.
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $q) use ($entry) {
            foreach ($entry['codes'] ?? [] as $code) {
                $q->orWhere('origin_country_code', strtoupper((string) $code));
            }
            foreach ($entry['match'] as $term) {
                $term = strtolower($term);

                if (strlen($term) <= 3) {
                    // Short ISO-style codes (e.g. "in", "kr") are only matched
                    // exactly, to avoid false positives from substring search.
                    $q->orWhereRaw('LOWER(country) = ?', [$term])
                        ->orWhereRaw('LOWER(production_countries) LIKE ?', ['%"'.$term.'"%']);
                } else {
                    $q->orWhereRaw('LOWER(country) LIKE ?', ['%'.$term.'%'])
                        ->orWhereRaw('LOWER(production_countries) LIKE ?', ['%'.$term.'%']);
                }
            }
        });
    }
}
