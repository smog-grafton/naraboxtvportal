<?php

namespace App\Services\ContentCreation;

use App\Models\Actor;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Resolve TMDB cast members to Actor rows without downloading portraits
 * (that happens in queued enrichment).
 *
 * People are reused by TMDB person ID. A legacy actor without a person ID
 * is only claimed when exactly one unlinked actor has that exact name and
 * its artwork came from TMDB (or it has none); otherwise a new linked
 * actor is created, so two different people who share a name are never
 * merged.
 */
class TmdbCastResolver
{
    /**
     * @param  array<int, array<string, mixed>>  $cast  TMDB cast in billing order
     * @return array<int, int> unique actor IDs in TMDB order
     */
    public function resolve(array $cast): array
    {
        $ids = [];
        foreach ($cast as $member) {
            $actor = $this->actorFor((array) $member);
            if ($actor && ! in_array($actor->id, $ids, true)) {
                $ids[] = $actor->id;
            }
        }

        return $ids;
    }

    /** @param  array<string, mixed>  $member */
    public function actorFor(array $member): ?Actor
    {
        $name = trim((string) ($member['name'] ?? ''));
        if ($name === '') {
            return null;
        }

        $personId = (int) ($member['tmdb_id'] ?? 0) ?: null;
        if ($personId === null) {
            return Actor::query()->firstOrCreate(['name' => $name], ['image' => '']);
        }

        if ($linked = Actor::query()->where('tmdb_person_id', $personId)->first()) {
            return $linked;
        }

        $legacy = Actor::query()->whereNull('tmdb_person_id')->where('name', $name)->limit(2)->get();
        if ($legacy->count() === 1 && $this->looksTmdbImported($legacy->first())) {
            try {
                $legacy->first()->forceFill(['tmdb_person_id' => $personId])->save();

                return $legacy->first();
            } catch (UniqueConstraintViolationException) {
                return Actor::query()->where('tmdb_person_id', $personId)->first();
            }
        }

        try {
            // actors.image is NOT NULL; the portrait is stored by enrichment.
            return Actor::query()->create(['name' => $name, 'tmdb_person_id' => $personId, 'image' => '']);
        } catch (UniqueConstraintViolationException) {
            return Actor::query()->where('tmdb_person_id', $personId)->first();
        }
    }

    private function looksTmdbImported(Actor $actor): bool
    {
        $image = trim((string) $actor->image);

        return $image === '' || str_contains($image, 'tmdb') || self::isRawTmdbPath($image);
    }

    /** A TMDB profile path stored as-is by older imports, e.g. "/abc123.jpg". */
    public static function isRawTmdbPath(string $image): bool
    {
        return (bool) preg_match('~^/[A-Za-z0-9]+\.(?:jpe?g|png|webp)$~', $image);
    }
}
