<?php

namespace App\Services\ContentCreation;

/**
 * Predictable layering of creation defaults in a form:
 * base defaults → selected template's permitted settings → staff overrides.
 *
 * "applied" remembers the value the last default/template wrote to each
 * managed field. A field whose current value differs from that is a staff
 * override: a different template never silently replaces it, but reports
 * a conflict so staff can explicitly choose to replace their edits. Fields
 * outside the template allowlist (all TMDB metadata) are never touched, so
 * TMDB selection and template selection work in either order.
 */
final class TemplateFormState
{
    /**
     * @param  array<string, mixed>  $current  form path => current value
     * @param  array<string, mixed>  $applied  form path => value last applied
     * @param  array<string, mixed>  $incoming  form path => template value
     * @return array{values: array<string, mixed>, applied: array<string, mixed>, conflicts: array<int, string>}
     */
    public static function merge(array $current, array $applied, array $incoming, bool $replaceOverrides = false): array
    {
        $values = [];
        $conflicts = [];

        foreach ($incoming as $path => $value) {
            $currentValue = $current[$path] ?? null;
            $overridden = array_key_exists($path, $applied)
                ? ! self::same($currentValue, $applied[$path])
                : ! self::blank($currentValue);

            if ($overridden && ! $replaceOverrides && ! self::same($currentValue, $value)) {
                $conflicts[] = $path;

                continue;
            }

            $values[$path] = $value;
        }

        // Keep free/premium/prices valid after mixing template values with
        // staff overrides; anything enforcement changes is written too.
        $access = array_intersect_key(array_merge($current, $values), array_flip(['is_free', 'is_premium', 'price_rent', 'price_buy']));
        foreach (TitleAccessRules::enforce($access) as $path => $value) {
            if (! self::same($access[$path] ?? null, $value) || array_key_exists($path, $values)) {
                $values[$path] = $value;
            }
        }

        return [
            'values' => $values,
            'applied' => array_merge($applied, $incoming),
            'conflicts' => $conflicts,
        ];
    }

    /**
     * Paths the staff member changed away from the applied defaults.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $applied
     * @return array<int, string>
     */
    public static function overrides(array $current, array $applied): array
    {
        return array_values(array_filter(
            array_keys($applied),
            fn (string $path): bool => ! self::same($current[$path] ?? null, $applied[$path]),
        ));
    }

    public static function same(mixed $a, mixed $b): bool
    {
        return self::normalise($a) === self::normalise($b);
    }

    private static function blank(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    private static function normalise(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_array($value)) {
            $items = array_map(fn ($item) => self::normalise($item), array_values($value));
            sort($items);

            return $items === [] ? null : $items;
        }
        if (is_numeric($value)) {
            return (string) (0 + $value);
        }

        return (string) $value;
    }
}
