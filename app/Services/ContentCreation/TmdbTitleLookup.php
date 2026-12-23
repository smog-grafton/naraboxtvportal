<?php

namespace App\Services\ContentCreation;

use App\Services\TmdbService;
use Illuminate\Support\Facades\Cache;

/**
 * Server-side TMDB access for title creation.
 *
 * Details are validated (the returned TMDB ID must match the request) and
 * cached by media kind + TMDB ID, so selecting a result, saving and the
 * queued enrichment all reuse one fetch. Browser-supplied hidden fields are
 * never trusted as TMDB data.
 */
class TmdbTitleLookup
{
    private const TTL_HOURS = 6;

    public function __construct(private readonly TmdbService $tmdb) {}

    /** @return array<string, mixed>|null raw, validated TMDB details */
    public function details(string $kind, int $tmdbId): ?array
    {
        if ($tmdbId < 1) {
            return null;
        }

        $key = 'tmdb:details:'.($kind === 'tv' ? 'tv' : 'movie').':'.$tmdbId;
        $cached = Cache::get($key);
        if (is_array($cached) && (int) ($cached['id'] ?? 0) === $tmdbId) {
            return $cached;
        }

        $data = $kind === 'tv' ? $this->tmdb->getTvShowDetails($tmdbId) : $this->tmdb->getMovieDetails($tmdbId);
        if (! is_array($data) || (int) ($data['id'] ?? 0) !== $tmdbId) {
            return null;
        }

        Cache::put($key, $data, now()->addHours(self::TTL_HOURS));

        return $data;
    }

    /** @return array<string, mixed>|null */
    public function formatted(string $kind, int $tmdbId): ?array
    {
        $raw = $this->details($kind, $tmdbId);
        if ($raw === null) {
            return null;
        }

        $formatted = $kind === 'tv' ? $this->tmdb->formatTvShowData($raw) : $this->tmdb->formatMovieData($raw);
        $formatted['release_date'] = self::releaseDate($formatted['release_date'] ?? null);

        return $formatted;
    }

    /**
     * Formatted details only when already cached (no network). Used inside
     * the create transaction, where TMDB must not be called.
     *
     * @return array<string, mixed>|null
     */
    public function cachedFormatted(string $kind, int $tmdbId): ?array
    {
        $raw = Cache::get('tmdb:details:'.($kind === 'tv' ? 'tv' : 'movie').':'.$tmdbId);
        if (! is_array($raw) || (int) ($raw['id'] ?? 0) !== $tmdbId) {
            return null;
        }

        $formatted = $kind === 'tv' ? $this->tmdb->formatTvShowData($raw) : $this->tmdb->formatMovieData($raw);
        $formatted['release_date'] = self::releaseDate($formatted['release_date'] ?? null);

        return $formatted;
    }

    /** @return array<string, mixed>|null */
    public function season(int $tvTmdbId, int $seasonNumber): ?array
    {
        $key = 'tmdb:season:'.$tvTmdbId.':'.$seasonNumber;
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $data = $this->tmdb->getSeasonDetails($tvTmdbId, $seasonNumber);
        if (! is_array($data)) {
            return null;
        }
        Cache::put($key, $data, now()->addHours(self::TTL_HOURS));

        return $data;
    }

    /**
     * Movies and TV are searched separately. Results are trimmed to what the
     * picker needs so Livewire state stays small.
     *
     * @return array<int, array{id: int, title: string, original_title: string, date: string, language: string}>
     */
    public function search(string $kind, string $query): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2) {
            return [];
        }

        $results = $this->tmdb->search($query, $kind === 'tv' ? 'tv' : 'movie')['results'] ?? [];

        return array_values(array_map(fn (array $result): array => [
            'id' => (int) $result['id'],
            'title' => (string) ($result['title'] ?? $result['name'] ?? ''),
            'original_title' => (string) ($result['original_title'] ?? $result['original_name'] ?? ''),
            'date' => (string) ($result['release_date'] ?? $result['first_air_date'] ?? ''),
            'language' => (string) ($result['original_language'] ?? ''),
        ], array_filter((array) $results, fn ($result): bool => is_array($result) && (int) ($result['id'] ?? 0) > 0)));
    }

    /** A four-digit year, or null when TMDB does not know it. Never 1970. */
    public static function year(mixed $date): ?string
    {
        $date = self::releaseDate($date);

        return $date === null ? null : substr($date, 0, 4);
    }

    /** A valid Y-m-d date, or null (left unset for staff correction). */
    public static function releaseDate(mixed $date): ?string
    {
        if ($date instanceof \DateTimeInterface) {
            return $date->format('Y-m-d');
        }
        $date = trim((string) $date);
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $match) || (int) $match[1] < 1870) {
            return null;
        }

        return checkdate((int) $match[2], (int) $match[3], (int) $match[1]) ? $date : null;
    }

    /** @param  array{id: int, title: string, original_title?: string, date?: string, language?: string}  $result */
    public static function optionLabel(array $result): string
    {
        $year = self::year($result['date'] ?? null);
        $label = ($result['title'] !== '' ? $result['title'] : 'Untitled').' ('.($year ?? 'year unknown').')';
        $original = trim((string) ($result['original_title'] ?? ''));
        if ($original !== '' && mb_strtolower($original) !== mb_strtolower($result['title'])) {
            $label .= ' — '.$original;
        }
        if (($result['language'] ?? '') !== '') {
            $label .= ' · '.strtoupper((string) $result['language']);
        }

        return $label.' · TMDB #'.$result['id'];
    }
}
