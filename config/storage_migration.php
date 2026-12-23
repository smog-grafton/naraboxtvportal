<?php

return [
    // Source remains the copied local legacy disk until every asset is
    // verified on object storage. "public" is the dynamic object-storage
    // upload alias, not a safe source for pre-cutover Laravel files.
    // Videos are deliberately excluded: NBX/Teletyde owns their delivery and
    // they must never be bulk-copied by this feature.
    'source_disk' => env('LARAVEL_ASSET_SOURCE_DISK', 'legacy_public'),
    // This remains local for as long as any copied pre-cutover files exist.
    // It is intentionally separate from source_disk so a mistaken migration
    // scan setting can never make ordinary image URLs skip local fallback.
    'legacy_disk' => env('LARAVEL_ASSET_LEGACY_DISK', 'legacy_public'),
    // These are logical keys from storage_targets.php, not Laravel's generic
    // "s3" disk. The migration UI requires an explicit enabled/writable
    // target and persists that key with every item so URLs always resolve via
    // the actual Contabo/R2 target that received the object.
    'default_public_target_key' => env('LARAVEL_ASSET_PUBLIC_TARGET'),
    'default_private_target_key' => env('LARAVEL_ASSET_PRIVATE_TARGET'),
    'resolver_enabled' => env('LARAVEL_ASSET_MIGRATION_RESOLVER_ENABLED', false),
    'batch_size' => (int) env('STORAGE_MIGRATION_BATCH_SIZE', 20),
    'queue_enabled' => (bool) env('STORAGE_MIGRATION_QUEUE_ENABLED', false),
    'queue' => 'asset-migration',
    // The Filament "Move files now" action handles a small reviewed batch in
    // the current request. Keep bulk work on queue workers to avoid tying up
    // PHP-FPM or shared-hosting request limits.
    'direct_max_files' => (int) env('STORAGE_MIGRATION_DIRECT_MAX_FILES', 100),
    'direct_max_bytes' => (int) env('STORAGE_MIGRATION_DIRECT_MAX_BYTES', 536_870_912),

    'categories' => [
        'actors' => ['prefix' => 'actors/', 'visibility' => 'public'],
        'articles' => ['prefix' => 'articles/', 'visibility' => 'public'],
        'backdrops' => ['prefix' => 'backdrops/', 'visibility' => 'public'],
        'creator-profiles' => ['prefix' => 'creator-profiles/', 'visibility' => 'public'],
        'partners' => ['prefix' => 'partners/', 'visibility' => 'public'],
        'payment-gateways' => ['prefix' => 'payment-gateways/', 'visibility' => 'public'],
        'production-companies' => ['prefix' => 'production-companies/', 'visibility' => 'public'],
        'subtitles' => ['prefix' => 'subtitles/', 'visibility' => 'public'],
        'thumbnails' => ['prefix' => 'thumbnails/', 'visibility' => 'public'],
        'tmdb' => ['prefix' => 'tmdb/', 'visibility' => 'public'],
        'vjs' => ['prefix' => 'vjs/', 'visibility' => 'public'],
        'creator-applications' => ['prefix' => 'creator-applications/', 'visibility' => 'private'],
        'payment-proofs' => ['prefix' => 'payment-proofs/', 'visibility' => 'private'],
        // This is intentionally present in scan results as skipped evidence.
        'videos' => ['prefix' => 'videos/', 'visibility' => 'excluded'],
    ],

    'ignored_filenames' => ['.DS_Store', '.gitignore'],
    'ignored_path_parts' => ['framework', 'cache', 'sessions', 'views', 'tmp', 'temp'],
];
