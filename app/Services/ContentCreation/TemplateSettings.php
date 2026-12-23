<?php

namespace App\Services\ContentCreation;

use App\Models\Category;
use App\Services\Media\TelegramProcessingProfile;
use App\Services\Storage\StorageTargetRegistry;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The explicit allowlist of reusable creation settings.
 *
 * Only these keys are ever persisted on a template. Title metadata, cast,
 * TMDB IDs, slugs, URLs, files, measurements, storage keys, job IDs, retry
 * flags (including "ignore source display dimensions"), approvals,
 * notification content and credentials are deliberately absent.
 */
final class TemplateSettings
{
    public const VJ_TRANSLATED_SLUG = 'vj-translated';

    public const VJ_TRANSLATED_NAME = 'VJ Translated';

    public const STANDARD_NAME = 'Standard';

    public const STANDARD_RENT = 1200;

    public const STANDARD_BUY = 3200;

    /** Source types the quick-create flow can create from a single link. */
    public const LINK_SOURCE_TYPES = [
        'telescope' => 'Telescope — Direct Telegram Import',
        'telescope_remote_url' => 'Remote URL — Telebot Import',
        'url' => 'External URL (direct playable)',
    ];

    public const QUALITIES = ['480p', 'auto', '720p', '1080p', '4K'];

    public const FORMATS = ['mp4', 'm4v', 'mov', 'mkv', 'webm', 'm3u8'];

    /** Allowlisted setting key => form state path. */
    private const FORM_PATHS = [
        'category_id' => 'category_id',
        'additional_category_ids' => 'categories',
        'is_free' => 'is_free',
        'is_premium' => 'is_premium',
        'price_rent' => 'price_rent',
        'price_buy' => 'price_buy',
        'is_featured' => 'is_featured',
        'download_enabled' => 'download_enabled',
        'metadata_source' => 'metadata_source',
        'source_type' => 'first_source.type',
        'source_quality' => 'first_source.quality',
        'source_format' => 'first_source.format',
        'source_storage_target' => 'first_source.storage_target',
        'source_processing_mode' => 'first_source.processing_mode',
    ];

    public const SOURCE_KEYS = ['source_type', 'source_quality', 'source_format', 'source_storage_target', 'source_processing_mode'];

    /** @return array<int, string> */
    public static function keys(string $kind): array
    {
        return array_values(array_filter(
            array_keys(self::FORM_PATHS),
            fn (string $key): bool => $kind === 'tv' || $key !== 'additional_category_ids',
        ));
    }

    /** @return array<string, string> setting key => form path */
    public static function formPaths(string $kind): array
    {
        return array_intersect_key(self::FORM_PATHS, array_flip(self::keys($kind)));
    }

    public static function vjTranslatedCategoryId(): ?int
    {
        $id = Category::query()->where('slug', self::VJ_TRANSLATED_SLUG)->value('id')
            ?? Category::query()->where('name', self::VJ_TRANSLATED_NAME)->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * The Standard settings every VJ gets without a saved row.
     *
     * @return array<string, mixed>
     */
    public static function base(string $kind): array
    {
        $vjTranslated = self::vjTranslatedCategoryId();

        return array_intersect_key([
            'category_id' => $vjTranslated,
            'additional_category_ids' => [],
            'is_free' => false,
            'is_premium' => true,
            'price_rent' => self::STANDARD_RENT,
            'price_buy' => self::STANDARD_BUY,
            'is_featured' => true,
            'download_enabled' => true,
            'metadata_source' => 'tmdb',
            'source_type' => 'telescope',
            'source_quality' => '720p',
            'source_format' => 'mp4',
            'source_storage_target' => 'auto',
            'source_processing_mode' => '720p_compact',
        ], array_flip(self::keys($kind)));
    }

    /**
     * Validate and normalise a candidate settings array. Unknown keys are
     * dropped (never stored), referenced records and option values are
     * checked, and the free/premium combination is made consistent.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function validate(array $input, string $kind): array
    {
        $input = array_intersect_key($input, array_flip(self::keys($kind)));
        foreach (['price_rent', 'price_buy', 'category_id'] as $nullable) {
            if (array_key_exists($nullable, $input) && ($input[$nullable] === '' || $input[$nullable] === [])) {
                $input[$nullable] = null;
            }
        }

        $processingModes = array_keys(TelegramProcessingProfile::MODES);
        $validated = Validator::make($input, [
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'additional_category_ids' => ['sometimes', 'array', 'max:20'],
            'additional_category_ids.*' => ['integer', 'distinct', Rule::exists('categories', 'id')],
            'is_free' => ['sometimes', 'boolean'],
            'is_premium' => ['sometimes', 'boolean'],
            'price_rent' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'price_buy' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'is_featured' => ['sometimes', 'boolean'],
            'download_enabled' => ['sometimes', 'boolean'],
            'metadata_source' => ['sometimes', Rule::in(['tmdb', 'manual'])],
            'source_type' => ['sometimes', Rule::in(array_keys(self::LINK_SOURCE_TYPES))],
            'source_quality' => ['sometimes', Rule::in(self::QUALITIES)],
            'source_format' => ['sometimes', Rule::in(self::FORMATS)],
            'source_storage_target' => ['sometimes', 'string', Rule::in(array_keys(app(StorageTargetRegistry::class)->selectOptions()))],
            'source_processing_mode' => ['sometimes', Rule::in(array_values(array_diff($processingModes, ['custom'])))],
        ], [], [
            'source_storage_target' => 'storage destination',
            'source_processing_mode' => 'processing mode',
        ])->validate();

        foreach (['is_free', 'is_premium', 'is_featured', 'download_enabled'] as $flag) {
            if (array_key_exists($flag, $validated)) {
                $validated[$flag] = (bool) $validated[$flag];
            }
        }
        foreach (['price_rent', 'price_buy'] as $price) {
            if (array_key_exists($price, $validated) && $validated[$price] !== null) {
                $validated[$price] = self::normalisePrice($validated[$price]);
            }
        }
        foreach (['category_id'] as $id) {
            if (array_key_exists($id, $validated) && $validated[$id] !== null) {
                $validated[$id] = (int) $validated[$id];
            }
        }
        if (isset($validated['additional_category_ids'])) {
            $validated['additional_category_ids'] = array_values(array_unique(array_map('intval', $validated['additional_category_ids'])));
        }

        if (($validated['source_type'] ?? null) === 'telescope' && ($validated['source_processing_mode'] ?? null) === 'direct_transfer') {
            throw ValidationException::withMessages([
                'source_processing_mode' => 'Direct Transfer is only available for Remote URL imports.',
            ]);
        }

        return TitleAccessRules::enforce($validated);
    }

    /**
     * Read the allowlisted settings out of a create/edit form state.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function fromFormState(array $state, string $kind): array
    {
        $settings = [];
        foreach (self::formPaths($kind) as $key => $path) {
            if (data_get($state, $path) !== null || array_key_exists($path, $state) || self::hasPath($state, $path)) {
                $settings[$key] = data_get($state, $path);
            }
        }
        if (isset($settings['additional_category_ids']) && ! is_array($settings['additional_category_ids'])) {
            $settings['additional_category_ids'] = [];
        }

        return $settings;
    }

    /**
     * Map settings to form state paths.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed> form path => value
     */
    public static function toFormState(array $settings, string $kind): array
    {
        $state = [];
        foreach (self::formPaths($kind) as $key => $path) {
            if (array_key_exists($key, $settings)) {
                $value = $settings[$key];
                if (in_array($key, ['price_rent', 'price_buy'], true) && $value !== null) {
                    $value = (string) self::normalisePrice($value);
                }
                $state[$path] = $value;
            }
        }

        return $state;
    }

    /**
     * The small source-defaults snapshot stored on a title.
     *
     * @param  array<string, mixed>  $settings
     * @return array{type: string, quality: string, format: string, storage_target: string, processing_mode: string}
     */
    public static function sourceSnapshot(array $settings): array
    {
        $base = self::base('movie');

        return [
            'type' => (string) ($settings['source_type'] ?? $base['source_type']),
            'quality' => (string) ($settings['source_quality'] ?? $base['source_quality']),
            'format' => (string) ($settings['source_format'] ?? $base['source_format']),
            'storage_target' => (string) ($settings['source_storage_target'] ?? $base['source_storage_target']),
            'processing_mode' => (string) ($settings['source_processing_mode'] ?? $base['source_processing_mode']),
        ];
    }

    /** Canonical RF derived from a preset; never invented here. */
    public static function rfForMode(?string $mode): ?int
    {
        $mode = (string) ($mode ?: 'auto');
        if (! TelegramProcessingProfile::compresses($mode) || $mode === 'custom') {
            return null;
        }

        return (int) TelegramProcessingProfile::normalize(['mode' => $mode])['rf'];
    }

    /** @param  array<string, mixed>  $settings */
    public static function summary(array $settings, string $kind): string
    {
        $parts = [];
        if (! empty($settings['is_free'])) {
            $parts[] = 'Free access';
        } else {
            $parts[] = ! empty($settings['is_premium']) ? 'Premium (subscription)' : 'Pay per title';
            if (($settings['price_rent'] ?? null) !== null && $settings['price_rent'] !== '') {
                $parts[] = 'Rent UGX '.number_format((float) $settings['price_rent']);
            }
            if (($settings['price_buy'] ?? null) !== null && $settings['price_buy'] !== '') {
                $parts[] = 'Buy UGX '.number_format((float) $settings['price_buy']);
            }
        }
        $parts[] = ! empty($settings['is_featured']) ? 'Homepage featured' : 'Not featured';
        $parts[] = ! empty($settings['download_enabled']) ? 'Downloads on' : 'Downloads off';

        $type = (string) ($settings['source_type'] ?? 'telescope');
        $source = self::LINK_SOURCE_TYPES[$type] ?? $type;
        if (in_array($type, ['telescope', 'telescope_remote_url'], true)) {
            $mode = (string) ($settings['source_processing_mode'] ?? 'auto');
            $rf = self::rfForMode($mode);
            $source .= ' · '.($settings['source_quality'] ?? '720p').' '.strtoupper((string) ($settings['source_format'] ?? 'mp4'))
                .' · '.(TelegramProcessingProfile::MODES[$mode] ?? $mode).($rf ? ' (RF '.$rf.')' : '')
                .' · Storage '.(($settings['source_storage_target'] ?? 'auto') === 'auto' ? 'Auto' : $settings['source_storage_target']);
        }
        $parts[] = ($kind === 'tv' ? 'Episode source: ' : 'Source: ').$source;

        return implode(' · ', $parts);
    }

    public static function normalisePrice(mixed $value): int|float
    {
        $number = (float) $value;

        return floor($number) === $number ? (int) $number : round($number, 2);
    }

    private static function hasPath(array $state, string $path): bool
    {
        $segments = explode('.', $path);
        $cursor = $state;
        foreach ($segments as $segment) {
            if (! is_array($cursor) || ! array_key_exists($segment, $cursor)) {
                return false;
            }
            $cursor = $cursor[$segment];
        }

        return true;
    }
}
