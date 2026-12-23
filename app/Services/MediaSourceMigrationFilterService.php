<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;

class MediaSourceMigrationFilterService
{
    /** @return array<string, string> */
    public static function options(): array
    {
        return [
            'legacy_present' => 'Legacy CDN source present',
            'legacy_without_object' => 'Legacy CDN without Object Storage',
            'object_present' => 'Object Storage source present',
            'without_object' => 'No Object Storage source',
        ];
    }

    public function applyToMovieOrEpisode(Builder $query, ?string $mode): Builder
    {
        return $this->applyMode(
            $query,
            $mode,
            fn (Builder $nested) => $this->whereDirectLegacy($nested, true),
            fn (Builder $nested) => $this->whereDirectObjectStorage($nested),
        );
    }

    public function applyToTvShow(Builder $query, ?string $mode): Builder
    {
        return $this->applyMode(
            $query,
            $mode,
            function (Builder $nested): void {
                $this->whereDirectLegacy($nested, false);
                $nested->orWhereHas('seasons.episodes', function (Builder $episode): void {
                    $this->whereDirectLegacy($episode, true);
                });
            },
            function (Builder $nested): void {
                $this->whereDirectObjectStorage($nested);
                $nested->orWhereHas('seasons.episodes', function (Builder $episode): void {
                    $this->whereDirectObjectStorage($episode);
                });
            },
        );
    }

    private function applyMode(
        Builder $query,
        ?string $mode,
        callable $legacyPredicate,
        callable $objectPredicate,
    ): Builder {
        return match ($mode) {
            'legacy_present' => $query->where(fn (Builder $nested) => $legacyPredicate($nested)),
            'legacy_without_object' => $query
                ->where(fn (Builder $nested) => $legacyPredicate($nested))
                ->whereNot(fn (Builder $nested) => $objectPredicate($nested)),
            'object_present' => $query->where(fn (Builder $nested) => $objectPredicate($nested)),
            'without_object' => $query->whereNot(fn (Builder $nested) => $objectPredicate($nested)),
            default => $query,
        };
    }

    private function whereDirectLegacy(Builder $query, bool $hasVideoUrl): void
    {
        if ($hasVideoUrl) {
            $query->where(function (Builder $nested): void {
                $this->whereColumnsMatchHosts($nested, ['video_url'], $this->legacyHosts());
                $nested->orWhereHas('videoSources', fn (Builder $source) => $this->whereLegacyVideoSource($source));
            });

            return;
        }

        $query->whereHas('videoSources', fn (Builder $source) => $this->whereLegacyVideoSource($source));
    }

    private function whereDirectObjectStorage(Builder $query): void
    {
        $query->whereHas('videoSources', function (Builder $source): void {
            $source->where('is_active', true)
                ->where(function (Builder $object): void {
                    $object->whereIn('type', [
                        'contabo',
                        'contabo_object_storage',
                        'tele_ob',
                        'nbx-engine',
                    ])
                        ->orWhereNotNull('nbx_asset_id')
                        ->orWhere(function (Builder $stored): void {
                            $stored->whereNotNull('storage_object_key')
                                ->where('storage_object_key', '<>', '');
                        })
                        ->orWhere(function (Builder $hosted): void {
                            $this->whereColumnsMatchHosts(
                                $hosted,
                                ['url', 'file_path', 'metadata'],
                                $this->objectStorageHosts(),
                            );
                        });
                });
        });
    }

    private function whereLegacyVideoSource(Builder $source): void
    {
        $source->where('is_active', true)
            ->where(function (Builder $nested): void {
                $this->whereColumnsMatchHosts(
                    $nested,
                    ['url', 'file_path', 'metadata'],
                    $this->legacyHosts(),
                );
            });
    }

    /** @param list<string> $columns @param list<string> $hosts */
    private function whereColumnsMatchHosts(Builder $query, array $columns, array $hosts): void
    {
        $first = true;
        foreach ($columns as $column) {
            foreach ($hosts as $host) {
                $method = $first ? 'where' : 'orWhere';
                $query->{$method}($column, 'like', '%'.$this->escapeLike($host).'%');
                $first = false;
            }
        }

        if ($first) {
            $query->whereRaw('1 = 0');
        }
    }

    /** @return list<string> */
    private function legacyHosts(): array
    {
        $hosts = (array) config('services.nbx_engine.legacy_cdn_hosts', ['cdn.naraboxtv.com']);

        return array_values(array_unique(array_filter(array_map(
            fn ($host): string => strtolower(trim((string) $host)),
            $hosts,
        ))));
    }

    /** @return list<string> */
    private function objectStorageHosts(): array
    {
        $hosts = ['nbxgen.naraboxtv.com', 'contabostorage.com', 'r2.cloudflarestorage.com', 'r2.dev'];
        foreach ((array) config('storage_targets.targets', []) as $target) {
            foreach (['public_url', 'endpoint'] as $field) {
                $host = parse_url((string) ($target[$field] ?? ''), PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    $hosts[] = strtolower($host);
                }
            }
        }

        return array_values(array_unique($hosts));
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
