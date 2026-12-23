<?php

namespace App\Services\ContentCreation;

/**
 * Server-side access/pricing consistency for movie and TV show attributes.
 *
 * Applied on create, edit, template save and template use, so a hidden or
 * stale form value can never leave a free title with paid offers. Missing
 * keys stay missing (they are never invented); deliberate zero/false values
 * are kept, and only blank strings become null.
 */
final class TitleAccessRules
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function enforce(array $attributes): array
    {
        foreach (['price_rent', 'price_buy'] as $price) {
            if (array_key_exists($price, $attributes) && is_string($attributes[$price]) && trim($attributes[$price]) === '') {
                $attributes[$price] = null;
            }
        }

        $free = array_key_exists('is_free', $attributes) ? (bool) $attributes['is_free'] : null;
        $premium = array_key_exists('is_premium', $attributes) ? (bool) $attributes['is_premium'] : null;

        // Both flags can only arrive together from tampered or stale input.
        // Never resolve that ambiguity by giving paid content away.
        if ($free === true && $premium === true) {
            $free = false;
            $attributes['is_free'] = false;
        }

        if ($free === true) {
            $attributes['is_free'] = true;
            $attributes['is_premium'] = false;
            $attributes['price_rent'] = null;
            $attributes['price_buy'] = null;
        }

        return $attributes;
    }
}
