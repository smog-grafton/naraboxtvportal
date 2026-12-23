# Contabo public playback gateway

## Cause and response boundary

The reported outage is network-dependent DNS/blocking of Contabo's shared
`usc1.contabostorage.com` hostname. The API previously exposed that hostname
directly. Changing storage endpoints would affect ingestion and signed storage
operations, and would not reliably cover legacy playback fields.

There is no shared VideoSourceResource. Movie and TV controllers serialize their
own detail payloads. PlayerController selects sources through
MediaSourceSelectionService, combines legacy fields with NBX/CDN metadata, then
returns several copies of the selected URL and source lists.

`App\Services\Media\PlaybackUrlResolver::resolve()` is the single hostname
translation implementation. It checks the parsed hostname against the configured
origin, then replaces only the HTTP(S) authority prefix. The original path,
encoding, tenant/bucket, query ordering, duplicate query keys, signatures and
fragment are copied verbatim. R2 and other hosts are unchanged. Invalid gateway
configuration returns the original URL.

`resolvePlayback()` applies that resolver to known playback URL fields and nested
source/quality lists. PlayerController invokes it at the final JSON response
boundary, after selection, manifest lookup and internal download synchronization.
No model accessor or storage service is changed.

## Files in this fix

- `app/Services/Media/PlaybackUrlResolver.php`
- `config/media.php`
- `.env.example` (three playback settings appended)
- `app/Http/Controllers/Api/PlayerController.php`
- `app/Http/Controllers/Api/MovieController.php`
- `app/Http/Controllers/Api/TVShowController.php`
- `app/Http/Controllers/Api/HeroController.php`
- `app/Http/Controllers/Api/ActorController.php`
- `app/Http/Controllers/Api/SearchController.php`
- `app/Http/Controllers/Api/LiveStreamController.php`
- `app/Http/Controllers/Api/Creator/CreatorBaseController.php`
- `app/Support/EditorialArticlePresenter.php`
- `tests/Unit/PlaybackUrlResolverTest.php`
- `tests/Feature/PublicPlaybackUrlTest.php`
- This deployment note.

The workspace already contained unrelated modified and untracked files. They are
not part of this playback fix; do not deploy the entire workspace indiscriminately.

## Public coverage and deliberate exclusions

| Response | Playback fields resolved |
| --- | --- |
| `GET /api/v1/player/{id}` (movie or TV episode; guest/free, rental, purchase, subscription) | `videoUrl`, `videoSources[].url`, `preferred_source.url`, `source_candidates[].url`, playback URL/MP4/HLS fields, nested `sources`, `qualities`, `locked_qualities`, Bunny direct/preview URLs |
| Movie list/detail/similar/selected-today and consumers of `formatMovieSummary` such as trending | `videoUrl`, including nested legacy-series episodes |
| TV-show detail | `seasons[].episodes[].videoUrl` |
| Hero, actor detail and search | Embedded movie `videoUrl` |
| Live stream list/detail | `stream_url` |
| Creator movie/episode source lists, detail and source status | Preview `url` and `public_url` through the shared creator formatter |
| Editorial article detail | `videoUrl` |

Creator/VJ-owned published content uses the same movie and player routes. Watch
history and playback-session responses contain IDs/progress, not playable URLs.
No ordinary movie/episode playback bypass was found in the final audit.

Downloads are outside this playback-only change. `downloadSources` (including
`source_url`/`file_path`), `playback.download_url` and the download authorization
endpoint retain their existing behavior, including signed S3 origin URLs.
Subtitles, thumbnails, storage metadata such as `storage_public_url`, admin
storage previews and worker/ingestion responses also remain unchanged.

## Cache and clients

Selected-today and trending caches contain models, not final playback JSON.
Resolution runs after those caches are read. Player responses are assembled per
request, including after optional CDN manifest lookup. No Laravel playback
response-cache middleware was found. No application cache flush is needed.
The sampled production movie-list response returned `Cache-Control: no-cache,
private` and `CF-Cache-Status: DYNAMIC`. Other edge rules were not inspected; if
the deployed edge explicitly caches other API JSON, invalidate only affected
API URLs there.

Next.js `lib/api.ts` and `lib/source-failover.ts` consume the backend URLs.
`lib/media-proxy.ts` already trusts subdomains of `naraboxtv.com`. The Expo mobile/TV
client's `src/api/player.ts` requests the same player endpoint, and
`app/watch/[id].tsx` consumes manifest URL fields. No frontend, Android, iOS or TV
code changes or app updates are required. An already open player needs a fresh
manifest request to receive the new hostname.

## Audit of remaining literal origin hostnames

Search application sources, config, routes, migrations, resources and tests with:

```sh
rg -n 'usc1\.contabostorage\.com' app config routes database resources tests .env.example
```

Remaining runtime occurrences are valid origin/storage configuration:

- `config/filesystems.php`, `config/services.php`, `config/storage_targets.php`:
  true S3 endpoints and bucket public-origin roots; unchanged by this fix.
- `app/Filament/Resources/ContaboObjectStorageBucketResource.php`: administrative
  origin examples/defaults; unchanged.
- `database/migrations/2026_05_06_000100_add_contabo_object_storage_support.php`:
  historical storage configuration; unchanged and not run on the application DB.
- `.env.example`: existing internal storage settings plus the new explicit origin
  matcher setting.
- `config/media.php`: intentional exact origin matcher for public serialization.
- Tests and documentation: origin fixtures, assertions and examples. Existing
  download/storage tests intentionally retain origin expectations.

No public controller contains a hard-coded Contabo hostname. A separate audit of
`videoUrl`, `video_url`, `stream_url`, `source_url`, `url`, source collections and
manifest builders established the response coverage above; a literal-host grep
alone would not detect database-backed URLs.

## Verification and deployment

The requested local MySQL database `naraboxt-lara` was inspected read-only on
2026-09-10. It had zero rows in `movies`, `episodes` and `video_sources`; the supplied
production source is therefore unavailable for an existing-row local check.
No rows or URLs were changed in that database. API tests use the separate
`naraboxt_lara_testing` database and verify origin rows remain unchanged after
public requests. Test fixtures include the exact supplied production-style URL.

The known gateway object was checked over the network: HEAD returned 200 with
`Content-Type: video/mp4`; GET with `Range: bytes=0-1023` returned 206, 1024 bytes,
`Content-Range: bytes 0-1023/417488797`, and permissive playback CORS headers.
This verifies the read gateway, not deployment of the backend patch.

A read-only production catalog request still returned an origin URL for movie
1377, confirming that production had not received this local patch at verification
time. The local application database being empty does not mean the production
catalog is empty.

Production catalog samples were passed through the actual local resolver, then
checked with HEAD (read-only, no media upload):

| Sample | Result |
| --- | --- |
| Movie 1349, `nbx` HLS master | Translated gateway URL returned 200, `application/vnd.apple.mpegurl` |
| Movie 1377, `nb-nbx` MP4 | Translated gateway URL returned 200, `video/mp4` |
| Movie 1427, R2 MP4 | URL remained identical and returned 200, `video/mp4` |

The sampled HLS master uses a relative rendition path (`480p/index.m3u8`), so
that next request stays on the gateway hostname. HLS files themselves were not
rewritten.

Automated verification passed: **94 tests, 390 assertions**, including 38 new
resolver/API cases. Coverage includes both buckets, the exact supplied example,
encoded paths and signed queries, null/empty input, hostname lookalikes, R2,
mixed 480p/720p/1080p sources, HLS, legacy fallback, cached models, kill-switch
rollback, TV episodes, all source types and paid/subscription entitlement checks.
Existing download, source reliability, legacy compatibility, storage target and
trending tests also passed. All 13 changed PHP files passed syntax checks; the
four new PHP files passed Pint. `git diff --check` passed for the changed files.

The regression command was run against the isolated test database:

```sh
DB_DATABASE=naraboxt_lara_testing APP_ENV=testing \
APP_CONFIG_CACHE=/tmp/narabox-playback-test-config.php \
php vendor/bin/phpunit \
  tests/Unit/PlaybackUrlResolverTest.php \
  tests/Feature/PublicPlaybackUrlTest.php \
  tests/Feature/MediaSourceReliabilityTest.php \
  tests/Feature/DownloadAuthorizationTest.php \
  tests/Unit/LegacyCdnUrlResolverTest.php \
  tests/Unit/VideoSourceLegacyCompatibilityTest.php \
  tests/Unit/ContaboObjectStorageServiceTest.php \
  tests/Feature/Storage/StorageTargetSelectionTest.php \
  tests/Feature/TrendingApiTest.php
```

The temporary `APP_CONFIG_CACHE` path must be absent so production cached config
cannot override the test database settings. RefreshDatabase migrations/fixtures
run only on the isolated test database, never on `naraboxt-lara`.

Deploy these code changes using the existing portal deployment process. Set:

```dotenv
CONTABO_PUBLIC_PROXY_ENABLED=true
CONTABO_ORIGIN_HOST=usc1.contabostorage.com
CONTABO_PUBLIC_BASE_URL=https://con-nbx.naraboxtv.com
```

Then rebuild configuration using the PHP version supported by the installed
dependencies (PHP 8.4 was used locally):

```sh
php artisan config:cache
```

Reload long-running HTTP workers or PHP OPcache through the normal deployment
process if applicable. No database migration, storage endpoint change, route
cache rebuild or broad `optimize:clear`/`cache:clear` is needed for this patch.
No production deployment or production configuration command was run locally.

After deploying, select an existing Contabo source read-only, request its movie
or episode player API with normal client credentials and any required entitlement,
and compare all playback URL fields against its stored origin. Repeat for both
`nbx` and `nb-nbx` and an R2 source. Verify range reads on the returned URL.

Rollback: set `CONTABO_PUBLIC_PROXY_ENABLED=false`, run `php artisan config:cache`
and reload long-running HTTP workers if applicable. The next fresh API response
returns stored origin URLs. With cached Laravel config, changing `.env` alone
does not activate either deployment or rollback. No DB rollback is involved.
