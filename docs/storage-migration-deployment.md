# Laravel asset migration to existing object storage

This migration moves only Laravel-owned files under `storage/app/public` such
as TMDB artwork, VJ images, creator applications, payment proofs, and
subtitles. It never queues `videos/`: those files already belong to the
Movie/Episode Video Sources → NBX/Teletyde pipeline and are deliberately
excluded.

The migration does **not** use Laravel's generic `s3` disk or the `AWS_*`
variables. It uses the same logical storage-target registry that the Movie and
Episode relation managers use. Laravel's `public` and `private` upload aliases
are also bound to this registry at boot, so new permanent application uploads
go straight to the selected object target rather than `storage/app/public`:

| Target key | Provider | Bucket | Typical use |
| --- | --- | --- | --- |
| `contabo_nbx` | Contabo | `nbx` | existing legacy object storage |
| `contabo_nb_nbx` | Contabo | `nb-nbx` | newer Contabo storage |
| `r2_nbx` | Cloudflare R2 | `nbx` | R2/custom-domain delivery |

The visible target labels, endpoints, public URL bases, capacity guardrails,
and writable states come from `config/storage_targets.php` plus the existing
Contabo/R2 environment settings. A stored migration item retains both its
logical target key and its Laravel disk, so its URL always resolves through the
actual selected bucket—not a generic `s3` label.

## Configure existing Contabo or R2

Keep the already-used target variables configured in the deployed `.env`, for
example the relevant `CONTABO_NB_NBX_*` values or `CLOUDFLARE_R2_*` values.
Enable the target only after its endpoint, bucket, public URL, and credentials
are valid. For optional defaults used by new Laravel artwork downloads, set:

```dotenv
LARAVEL_ASSET_PUBLIC_TARGET=contabo_nb_nbx
LARAVEL_ASSET_PRIVATE_TARGET=contabo_nbx
LARAVEL_ASSET_SOURCE_DISK=legacy_public
LARAVEL_ASSET_MIGRATION_RESOLVER_ENABLED=false
```

These values are target keys, never bucket secrets. Do not put object-storage
credentials in Git. The generic `AWS_*` variables are only for Laravel's
optional generic `s3` disk and are not required for this NaraBox flow.

After this cutover, set `FILESYSTEM_DISK=public`. The application binds the
`public` and `private` aliases to the configured logical object targets on each
boot, and Livewire/Filament temporary uploads use `public` too. The only local
disk left is `legacy_public`, which is read by the migration and legacy URL
fallback only; no new application upload writes to it. Restart queue workers
after deployment so already-dispatched migration jobs use the same atomic
claim logic as **Move files now**:

```bash
php artisan optimize:clear
php artisan queue:restart
```

## Add a future target without a code deployment

Open **Admin → System → Object Storage Targets** and create an S3-compatible
target. Supply its stable key, provider, endpoint, region, bucket, public URL
base, path style, capacity guardrail, and write credentials. Credentials are
encrypted at rest with `APP_KEY`, are never displayed after save, and are never
included in target/API responses.

Once saved, the target immediately appears in:

- Movie and Episode Video Sources (`Storage destination`)
- Storage Migration scans (`Public asset destination` / `Private asset destination`)
- Storage Migration health tests

No Movie, Episode, or Video Source schema change is needed. Disable a target
instead of deleting it after it has received media, so historic source and
migration records continue resolving.

For Telescope uploads, configure Teletyde once with the worker-only Portal
target endpoint and the same bearer token as `PORTAL_WORKER_API_TOKEN`:

```dotenv
PORTAL_STORAGE_TARGETS_URL=https://portal.naraboxtv.com/api/v1/worker/storage-targets
PORTAL_STORAGE_TARGETS_TOKEN=the-same-worker-token
```

Teletyde fetches a newly selected managed target over HTTPS only when needed,
holds its write credentials in process memory, and does not copy them into its
environment or SQLite job state. Static Contabo/R2 targets continue using the
existing Teletyde environment configuration.

NBX Engine uses the same endpoint for automatic and explicit target selection:

```dotenv
NBX_PORTAL_STORAGE_TARGETS_URL=https://portal.naraboxtv.com/api/v1/worker/storage-targets
NBX_PORTAL_STORAGE_TARGETS_TOKEN=the-same-worker-token
```

Without those worker-only settings, static Contabo/R2 target keys continue to
work, but a newly Filament-managed target is intentionally unavailable to NBX
rather than being accepted and failing during processing.

## Safe sequence

1. Deploy the code and run the migrations:

   ```bash
   php artisan migrate --force
   php artisan optimize:clear
   ```

2. Open **Admin → System → Storage Targets** to confirm Contabo/R2 status,
   then open **Admin → System → Storage Migration**.
3. Click **Test object storage**, select the real target by label/bucket, and
   confirm its write/read/delete check succeeds.
4. Click **Scan Laravel assets**, explicitly choose a public and private target,
   and leave **Dry run** on for the first scan. Review the target column and
   skipped `videos/` rows.
5. Scan again without dry run only after review. For a small urgent asset batch,
   choose **Move files now**, select the reviewed or already-queued scan, enter
   the exact number of next pending files to transfer, and wait for its
   upload-and-size-verification result in the same request. It is capped at
   `STORAGE_MIGRATION_DIRECT_MAX_FILES=100` and
   `STORAGE_MIGRATION_DIRECT_MAX_BYTES=536870912` (512 MB) by default, never
   moves `videos/`, and never deletes a local source by default. For larger or
   long-running batches choose **Queue migration** instead; it performs one
   resumable streaming upload per item.
6. Confirm all eligible items are verified, then enable the resolver:

   ```bash
   LARAVEL_ASSET_MIGRATION_RESOLVER_ENABLED=true
   php artisan optimize:clear
   ```

7. Smoke-test portal artwork and private download flows. Only then, if the
   run was intentionally configured for it, remove verified local copies:

   ```bash
   php artisan storage:migration-cleanup RUN_ID --confirm
   ```

The cleanup command refuses runs that lack logical target keys or whose source
and destination disk overlap.

## CLI equivalent

```bash
php artisan storage:migration-scan --dry-run \
  --public-target=contabo_nb_nbx \
  --private-target=contabo_nbx

php artisan storage:migration-scan \
  --public-target=contabo_nb_nbx \
  --private-target=contabo_nbx

php artisan storage:migrate RUN_ID
php artisan storage:migration-status RUN_ID
php artisan storage:migration-verify RUN_ID
php artisan storage:migration-references
```

Use a persistent queue worker or a `queue:work --once` cron appropriate for
the host. Storage migration jobs are small and resumable; the HTTP request
only queues them.
