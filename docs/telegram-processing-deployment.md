# Telegram processing: manual Portal upload

The complete engineering audit, worker behavior, exact production commands and real-media benchmarks live in the telebot repository at `docs/telegram-processing.md` (GitHub repository `smog-grafton/nextyde`). Telebot is pushed independently; this Laravel worktree remains local for manual upload.

## Portal changes for this feature

Upload these implementation files along with their existing Telescope prerequisites:

- `app/Services/Media/TelegramProcessingProfile.php` — validated structured profile contract; Telegram processing modes plus remote `direct_transfer`, integer RF 18–30, allowed dimensions/frame rates/speeds, and explicit optional audio index.
- `app/Services/TelescopeImportService.php` — profiles, retry attempts, cancellation, progress/results, actual savings, validated completion gating, primary activation only after readiness.
- `app/Services/TelebotClientService.php` — structured processing payload on existing authenticated Telescope API.
- `app/Http/Controllers/Api/TeletydeStorageEventController.php` — signed callback validation for processing stages/results/attempts.
- `app/Filament/Resources/Concerns/ManagesTelescopeVideoSources.php` — shared Processing section, context-sensitive fields, cancellation, diagnostics and measured savings.
- `app/Filament/Resources/MovieResource/RelationManagers/VideoSourcesRelationManager.php`
- `app/Filament/Resources/EpisodeResource/RelationManagers/VideoSourcesRelationManager.php`
- `resources/views/filament/resources/telescope-processing-details.blade.php`

Review/tests: `tests/Feature/TelegramProcessingContractTest.php`, `tests/Fixtures/telegram-processing-contract.json` (mirrors telebot `contracts/processing-v1.json`), existing `tests/Feature/TelescopeImportTest.php` and `tests/Feature/NbxVideoSourceEditContractTest.php`.

Existing Telescope prerequisites, already present in this worktree before the audit, must also exist in production: `app/Models/TeletydeStorageEvent.php`, `app/Console/Commands/SyncTelescopeVideoSources.php`, `database/migrations/2026_09_07_120000_create_teletyde_storage_events_table.php`, callback route in `routes/api.php`, scheduled polling in `routes/console.php`, and Telebot configuration in `config/services.php`. Existing `VideoSource` Telescope handling/storage URL resolver integration must accompany a first-time Telescope deployment. Preserve other uncommitted work when packaging these files.

## Database and release

No new Laravel processing columns or migrations were required. `video_sources.metadata` contains the request/result/progress; existing size, duration, storage and primary/active fields retain their semantics. `telegram_imports` is the separate legacy CDN inbox; NBX and Backfill NBX remain unchanged.

Read-only local SHOW/DESCRIBE/SELECT found zero local movie/source/import rows. The pre-existing callback-table migration was unapplied. No live database data was altered.

After uploading Portal files:

```bash
php artisan migrate:status
php artisan migrate --path=database/migrations/2026_09_07_120000_create_teletyde_storage_events_table.php --force
php artisan config:cache
php artisan view:clear
php artisan queue:restart
php artisan telescope:sync-video-sources --limit=100
```

Keep the existing `php artisan schedule:run` every minute. No new Laravel transcoder worker is needed. Teletyde runs **one `python -m app.web` process** with persistent state, Telegram session and temp volume, ffmpeg/ffprobe/HandBrakeCLI installed, storage credentials, and `TELESCOPE_ENABLED=true`. Set matching Portal/Teletyde `TELESCOPE_CALLBACK_SECRET` and Portal `TELEBOT_WORKER_API_TOKEN` / worker `WORKER_API_TOKEN`. Callback URL is `/api/v1/teletyde/storage-events`.

Deploy worker and Portal together: new Portal imports require the worker's validated result before activation. Existing legacy Telescope records without the version-1 marker retain their prior completion behavior.

Run isolated tests:

```bash
DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --compact --filter='TelescopeImportTest|TelegramProcessingContractTest|NbxVideoSourceEditContractTest'
```

Verification: 19 tests / 92 assertions passed for these suites. Real media benchmarks are recorded in telebot. Live Telegram/object-storage transfers, production container build, and physical iOS/Android-TV playback were not executed in the development audit.
