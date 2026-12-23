<?php

namespace App\Services;

use App\Models\CatalogPlatformPolicy;
use App\Models\Movie;
use App\Models\TVShow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/** Applies the iOS catalogue policy without changing the Android, TV or web catalogue. */
class CatalogVisibilityService
{
    public function platform(?Request $request = null): string
    {
        $platform = strtolower((string) ($request ?? request())->header('X-NaraBox-Platform', ''));

        return match ($platform) {
            'ios', 'ios_mobile' => 'ios',
            default => $platform,
        };
    }

    public function iosPolicy(): ?CatalogPlatformPolicy
    {
        if (request()->attributes->has('catalogue.ios_policy')) {
            return request()->attributes->get('catalogue.ios_policy');
        }
        if (! Schema::hasTable('catalog_platform_policies')) {
            return null;
        }

        $policy = CatalogPlatformPolicy::query()->where('platform', 'ios')->first();
        request()->attributes->set('catalogue.ios_policy', $policy);

        return $policy;
    }

    public function isRestrictedIos(?Request $request = null): bool
    {
        return $this->platform($request) === 'ios'
            && ($this->iosPolicy()?->restrictionEnabled() ?? false);
    }

    /** @template TModel of Movie|TVShow @param Builder<TModel> $query @return Builder<TModel> */
    public function apply(Builder $query, ?Request $request = null): Builder
    {
        if (! $this->isRestrictedIos($request)) {
            return $query;
        }

        return $query->ugandanContent();
    }

    public function isVisible(Model $content, ?Request $request = null): bool
    {
        if (! $this->isRestrictedIos($request)) {
            return true;
        }

        return ($content instanceof Movie || $content instanceof TVShow) && $content->isUgandanContent();
    }

    public function cacheDimension(?Request $request = null): string
    {
        if (! $this->isRestrictedIos($request)) {
            return 'full-'.$this->platform($request);
        }

        $policy = $this->iosPolicy();
        return 'ios-uganda-v2-'.($policy?->version ?? 0);
    }

    public function clientPolicy(): array
    {
        return [
            'restricted' => $this->isRestrictedIos(),
            'allowed_country_codes' => $this->isRestrictedIos() ? ['UG'] : [],
            'version' => (int) ($this->iosPolicy()?->version ?? 0),
            'cache_key' => $this->cacheDimension(),
        ];
    }
}
