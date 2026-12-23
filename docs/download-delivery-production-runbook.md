# Download delivery production runbook

## Scope and evidence

This release removes remote movie delivery from the Portal PHP-FPM pool. It
does **not** deploy anything to the VPS; production must follow the procedure
below.

The original download flow could issue a Laravel-signed `downloads.file` URL
when object-storage signing failed. That URL ultimately called a Guzzle stream
loop with a 21,600-second timeout and `set_time_limit(0)`. One slow movie could
therefore retain one PHP-FPM child for its whole transfer. With the observed
eight-child pool, eight concurrent slow downloads could starve login, payment,
admin, and catalogue requests. This is a confirmed exhaustion mechanism; it
does not prove that no other fault contributed to the recorded outage.

The local `naraboxt-lara` database was inspected before this release:

- `download_sources` has the needed nullable `storage_target_key` column.
- `video_sources` has `storage_target_key` and `storage_object_key`.
- The local database currently has no `download_sources`, no `video_sources`,
  no managed targets, and no Contabo bucket rows. It cannot reproduce the
  cited production source IDs or identify the production primary target's
  missing field.

Use the diagnostic command below on production after configuration is cached;
it reports presence only and never prints credentials or presigned URLs.

## Delivered behaviour

- `POST /api/v1/downloads/{id}/authorize` performs the existing availability,
  copyright, catalogue, and entitlement checks, then returns a 24-hour,
  bucket-scoped temporary object-storage URL.
- `GET /api/v1/downloads/{id}` remains compatible with authenticated and
  previously issued Laravel-signed links. It now redirects to a fresh provider
  URL. It does not proxy a remote response through PHP.
- An unavailable target, unknown target key, target/URL mismatch, object-key
  failure, or signing failure returns `503 DOWNLOAD_DELIVERY_UNAVAILABLE` with
  `retryable: true`; it does not fall back to a PHP movie transfer.
- An old local file can use `X-Accel-Redirect` only when an explicit internal
  Nginx location and `DOWNLOAD_LOCAL_ACCEL_INTERNAL_PREFIX` are configured.
  Otherwise it also fails safely rather than being read by PHP.
- URL ownership is bucket-specific. Tenant-prefixed path-style, normal
  path-style, virtual-host-style, custom public/CDN URLs, URL-encoded object
  names, and query strings are handled. An endpoint hostname by itself is not
  sufficient to sign an object.
- Runtime Contabo API credential discovery is limited to the legacy primary
  target. It is never copied into the secondary or managed target.
- `videos:sync-downloads` now carries a video source's `storage_target_key`
  into new download rows and backfills an existing matching row that lacks it.
- Repetitive successful entitlement, player-manifest, and download-link logs
  are disabled by default. Entitlement configuration warnings and storage
  delivery failures remain logged.

## Required configuration

Keep real credentials only in the VPS `.env`; never commit or paste them into
PHP or a ticket. The two Contabo targets must have distinct, internally
consistent identity settings:

```dotenv
# Primary/legacy target (may intentionally use CONTABO_OBJECT_STORAGE_* fallbacks)
CONTABO_NBX_ENABLED=true
CONTABO_NBX_DISK=contabo_nbx
CONTABO_NBX_ENDPOINT=https://usc1.contabostorage.com
CONTABO_NBX_BUCKET=nbx
CONTABO_NBX_PUBLIC_URL=https://usc1.contabostorage.com/<tenant-id>:nbx
CONTABO_NBX_ACCESS_KEY_ID=<primary-key>
CONTABO_NBX_SECRET_ACCESS_KEY=<primary-secret>

# Secondary target: independent bucket and credentials
CONTABO_NB_NBX_ENABLED=true
CONTABO_NB_NBX_DISK=contabo_nb_nbx
CONTABO_NB_NBX_ENDPOINT=https://usc1.contabostorage.com
CONTABO_NB_NBX_BUCKET=nb-nbx
CONTABO_NB_NBX_PUBLIC_URL=https://usc1.contabostorage.com/<tenant-id>:nb-nbx
CONTABO_NB_NBX_ACCESS_KEY_ID=<secondary-key>
CONTABO_NB_NBX_SECRET_ACCESS_KEY=<secondary-secret>

# Production log volume controls
LOG_CHANNEL=daily
LOG_STACK=daily
LOG_LEVEL=info
LOG_DAILY_DAYS=14
DOWNLOAD_LOG_ISSUED_URLS=false
MEDIA_ACCESS_LOG_DECISIONS=false
PLAYBACK_LOG_RESPONSE_METADATA=false
```

The primary target may instead use the pre-existing
`CONTABO_OBJECT_STORAGE_ACCESS_KEY` and `CONTABO_OBJECT_STORAGE_SECRET_KEY`
fallbacks. Do not configure secondary credentials that way. The diagnostic
command is the authority for what the running, cached application sees:

The target registry now records whether each primary identity field is a legacy
fallback while configuration is built. That fixes the previous `env()` lookup
at request time, which could overwrite explicit `CONTABO_NBX_*` settings after
`config:cache` had been generated.

```bash
cd /home/smogcoders/web/portal.naraboxtv.com/public_html
sudo -u smogcoders -H php artisan storage:diagnose-targets

# Run one command per representative object URL. This generates no output URL.
sudo -u smogcoders -H php artisan storage:diagnose-targets \
  --url='https://usc1.contabostorage.com/<tenant-id>:nbx/videos/example.mp4' --verify
sudo -u smogcoders -H php artisan storage:diagnose-targets \
  --url='https://usc1.contabostorage.com/<tenant-id>:nb-nbx/videos/example.mp4' --verify
```

`temporary URL generated` proves local signing configuration. `provider object
found` additionally performs a small provider existence request; neither result
downloads a movie. A source whose stored target key disagrees with its URL must
be corrected or migrated—Portal will not guess another bucket.

## Legacy external-source risk

An arbitrary remote source, including a legacy Bunny URL, is no longer eligible
for the former PHP proxy fallback. It must be migrated to a configured
bucket-specific storage target, or be delivered through a provider-side
authorization/token mechanism that has been explicitly configured and tested.
Until then, an entitled download request correctly returns
`503 DOWNLOAD_DELIVERY_UNAVAILABLE`; this protects the Portal pool but means
the affected title needs data/configuration work before it can be downloaded.

## Optional legacy-local delivery through Nginx

Set this only if protected legacy local downloads still exist:

```dotenv
DOWNLOAD_LOCAL_ACCEL_INTERNAL_PREFIX=/_narabox-protected-downloads
```

Create a domain-specific Hestia template by copying the active standalone
Nginx/PHP-FPM template, rather than editing `default.tpl` or generated domain
configuration. Add this location inside both HTTP and HTTPS server blocks,
before the generic `location /` block (adjust the alias only if the Laravel
release path differs):

```nginx
location ^~ /_narabox-protected-downloads/ {
    internal;
    alias /home/%user%/web/%domain%/public_html/storage/app/public/;
    default_type application/octet-stream;
    add_header Accept-Ranges bytes always;
}
```

Example preparation for standalone Nginx/PHP-FPM:

```bash
sudo cp /usr/local/hestia/data/templates/web/nginx/php-fpm/default.tpl \
  /usr/local/hestia/data/templates/web/nginx/php-fpm/narabox-downloads.tpl
sudo cp /usr/local/hestia/data/templates/web/nginx/php-fpm/default.stpl \
  /usr/local/hestia/data/templates/web/nginx/php-fpm/narabox-downloads.stpl
# Edit both copied templates, select narabox-downloads for portal.naraboxtv.com
# in Hestia, then rebuild that domain and validate the generated Nginx config.
sudo nginx -t
```

For an Nginx+Apache Hestia installation, use the matching proxy template path
instead. Hestia regenerates domain configs, so a hand edit to a generated vhost
will not survive a rebuild. Hestia documents the template locations, custom
copy requirement, and rebuild behaviour at
<https://hestiacp.com/docs/server-administration/web-templates>.

Do not expose this internal path publicly. `internal` is required; without it,
the alias would bypass Laravel authorization.

## Deployment

No migration is introduced by this release. Do not flush Redis, sessions,
queues, MariaDB, or reboot the VPS.

1. Locally, run the focused tests and inspect the diff.

   ```bash
   vendor/bin/phpunit --configuration phpunit.xml --testdox \
     tests/Feature/DownloadAuthorizationTest.php \
     tests/Unit/ContaboObjectStorageServiceTest.php \
     tests/Feature/Storage/StorageTargetSelectionTest.php
   ```

2. Deploy the reviewed release using the normal release process. Preserve a
   known-good release directory for rollback. On the VPS, update `.env` first,
   including both target credential pairs and the log controls. Do not set the
   X-Accel environment variable until its Nginx location has been deployed.

3. From the release directory, cache only Laravel configuration/routes/views
   and reload workers. There is no reason to run a database migration solely
   for this change.

   ```bash
   cd /home/smogcoders/web/portal.naraboxtv.com/public_html
   sudo -u smogcoders -H composer install --no-dev --prefer-dist --optimize-autoloader
   sudo -u smogcoders -H php artisan optimize:clear
   sudo -u smogcoders -H php artisan config:cache
   sudo -u smogcoders -H php artisan route:cache
   sudo -u smogcoders -H php artisan view:cache
   sudo -u smogcoders -H php artisan queue:restart
   ```

4. If the Hestia PHP-FPM or Nginx template was changed, test and reload those
   services after confirming the active PHP version/pool name. Use reload, not
   a VPS reboot.

   ```bash
   sudo nginx -t && sudo systemctl reload nginx
   sudo systemctl reload php8.4-fpm # replace 8.4 only after checking the active unit
   ```

5. Run `storage:diagnose-targets` for one known object from each Contabo bucket
   before exposing the release to customers.

## Post-deployment verification

For one authorized free title and one paid/rental/subscription title per
target, call the authorization endpoint. Check the JSON metadata but do not
write the temporary URL to a shared log. Make a `Range: bytes=0-0` request to
the URL in a protected shell session; expect the provider to return `206` and
`Accept-Ranges: bytes` where supported.

Verify an old Laravel-signed Portal URL returns a quick `302` to a provider URL
and that its response body is empty. Verify an invalid/disabled target returns
`503 DOWNLOAD_DELIVERY_UNAVAILABLE`, then immediately test login, player,
catalogue, payment initiation, and Filament in parallel.

For a controlled concurrency test, obtain temporary URLs for eight authorized
test files and start rate-limited range transfers directly against object
storage. While they run, poll a lightweight Portal endpoint with a five-second
deadline. Portal API latency must remain normal because no PHP-FPM child is
transferring those objects. Use non-production media or a limited range; do not
download eight complete movies merely for this test.

## Runtime recommendations

- Keep the current eight PHP-FPM children initially. Measure pool RSS and the
  private FPM status endpoint after offloading downloads; only then calculate a
  safe capacity with OS/DB/Redis headroom. Raising `pm.max_children` cannot fix
  full-movie PHP streaming.
- Use a custom Hestia PHP-FPM template for the portal pool. Add slow-request
  logging (for example `request_slowlog_timeout = 10s` plus an owned `slowlog`
  path), a finite API `request_terminate_timeout` such as 120s after confirming
  normal requests fit it, and a suitable `listen.backlog` such as 1024. Do not
  apply a short request timeout to dedicated import workers.
- Keep `/status` private (loopback/VPN/IP allow-list) and graph active/idle
  workers, `max children reached`, listen-queue length, worker RSS, Nginx 499/
  502/504 rates, Redis latency/blocked clients, and MariaDB slow queries.
- Keep Nginx FastCGI timeouts bounded for application requests; do not restore
  21,600-second API delivery timeouts. Object storage owns long transfers.
- `LOG_CHANNEL=daily`, `LOG_LEVEL=info`, and 14-day retention prevent another
  unbounded single Laravel log. Keep payment, security, storage-failure, and
  entitlement-configuration warnings; enable successful decision/playback
  traces only briefly during an incident.
- Treat the earlier origin TLS verification warning and PHP-FPM read-only
  filesystem warning as separate investigations. They were not established as
  the cause of this worker-saturation mechanism.

## Rollback

If provider URL generation is unexpectedly failing, restore the previous
reviewed application release, restore its prior `.env` values, rebuild Laravel
configuration, run `php artisan queue:restart`, and reload PHP-FPM. No data
migration from this release needs reversal. Do **not** re-enable an unlimited
PHP remote-download proxy as an emergency workaround; repair the affected
target configuration or mark only its source unavailable instead.
