# NaraBox TV production operations

Run these commands from the Hestia VPS after the Laravel release is present at:

\`\`\`text
/home/smogcoders/web/portal.naraboxtv.com/public_html
\`\`\`

## Deploy once

Keep all existing credentials. Add these non-secret settings to the production
\`.env\` before caching Laravel configuration:

\`\`\`dotenv
FILESYSTEM_DISK=public
LARAVEL_ASSET_PUBLIC_TARGET=r2_nbx
LARAVEL_ASSET_PRIVATE_TARGET=r2_nbx
LARAVEL_ASSET_SOURCE_DISK=legacy_public
LARAVEL_ASSET_LEGACY_DISK=legacy_public
LARAVEL_ASSET_MIGRATION_RESOLVER_ENABLED=false
LARAVEL_ASSET_MIGRATION_QUEUE_ENABLED=false
QUEUE_CONNECTION=redis
QUEUE_PAYMENTS_CONNECTION=redis
QUEUE_COMMUNICATIONS_CONNECTION=redis
QUEUE_CAMPAIGNS_CONNECTION=redis
QUEUE_IMPORTS_CONNECTION=redis
QUEUE_CDN_PROXY_CONNECTION=redis
QUEUE_ASSET_MIGRATION_CONNECTION=redis
QUEUE_SCHEDULED_FALLBACK_ENABLED=false
QUEUE_SCHEDULED_RESTART_ENABLED=false
\`\`\`

\`\`\`bash
cd /home/smogcoders/web/portal.naraboxtv.com/public_html
sudo -u smogcoders -H composer install --no-dev --prefer-dist --optimize-autoloader
sudo -u smogcoders -H php artisan migrate --force
sudo -u smogcoders -H php artisan optimize:clear
sudo -u smogcoders -H php artisan config:cache
sudo -u smogcoders -H php artisan route:cache
sudo -u smogcoders -H php artisan view:cache
sudo -u smogcoders -H php artisan storage:link
sudo -u smogcoders -H php artisan schedule:list
\`\`\`

Do not enable the asset-migration queue or resolver in this release. New TMDB
artwork writes to the chosen object target; copied legacy media remains local
until a reviewed migration is complete.

## Install the Redis workers

These services process new work in Redis; they do not consume the historical
database backlog:

\`\`\`bash
cd /home/smogcoders/web/portal.naraboxtv.com/public_html
sudo install -m 0644 deploy/systemd/naraboxtv-*.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now \
  naraboxtv-scheduler \
  naraboxtv-queue-payments \
  naraboxtv-queue-communications \
  naraboxtv-queue-campaigns \
  naraboxtv-queue-short \
  naraboxtv-queue-imports \
  naraboxtv-queue-cdn-proxy
sudo systemctl status \
  naraboxtv-scheduler \
  naraboxtv-queue-payments \
  naraboxtv-queue-communications \
  naraboxtv-queue-campaigns \
  naraboxtv-queue-short \
  naraboxtv-queue-imports \
  naraboxtv-queue-cdn-proxy --no-pager
\`\`\`

After later deployments:

\`\`\`bash
sudo -u smogcoders -H php artisan queue:restart
sudo systemctl restart \
  naraboxtv-scheduler \
  naraboxtv-queue-payments \
  naraboxtv-queue-communications \
  naraboxtv-queue-campaigns \
  naraboxtv-queue-short \
  naraboxtv-queue-imports \
  naraboxtv-queue-cdn-proxy
\`\`\`

## Diagnose the old database backlog first

The inspection below reports job classes, ages, and queue state without
printing serialized payloads or modifying jobs:

\`\`\`bash
cd /home/smogcoders/web/portal.naraboxtv.com/public_html
sudo -u smogcoders -H php artisan queue:diagnose --connection=database --inspect=25000
sudo -u smogcoders -H php artisan queue:failed
sudo -u smogcoders -H php artisan runtime:heartbeat
\`\`\`

Reroute only a reviewed exact class. The first command is a dry run; only the
second changes jobs:

\`\`\`bash
sudo -u smogcoders -H php artisan queue:reroute-legacy 'App\Jobs\ReconcilePaymentTransaction' --to=critical-payments
sudo -u smogcoders -H php artisan queue:reroute-legacy 'App\Jobs\ReconcilePaymentTransaction' --to=critical-payments --apply
\`\`\`

For inspected legacy payment/email work that must be drained before rerouting,
use the dedicated recovery workers—not a broad default worker:

\`\`\`bash
sudo systemctl enable --now naraboxtv-queue-legacy-payments naraboxtv-queue-legacy-communications
sudo journalctl -u naraboxtv-queue-legacy-payments -u naraboxtv-queue-legacy-communications --since '15 minutes ago' --no-pager
\`\`\`

Never run \`queue:retry all\`, \`queue:clear\`, or a generic database default
worker against this backlog. Retry only an inspected, known-safe failed job by
UUID.

## Verify the fixes

\`\`\`bash
cd /home/smogcoders/web/portal.naraboxtv.com/public_html
sudo -u smogcoders -H php artisan schedule:list
sudo -u smogcoders -H php artisan queue:diagnose --connection=redis --inspect=50
sudo -u smogcoders -H php artisan queue:diagnose --connection=database --inspect=50

# NARABOX_IOS_API_KEY must already be defined in the server shell/environment.
curl -fsS -H "X-NaraBox-API-Key: \${NARABOX_IOS_API_KEY}" \
  -H 'X-NaraBox-Platform: ios' \
  'https://portal.naraboxtv.com/api/v1/bootstrap?platform=ios' \
  | jq '.data.catalog_policy'
\`\`\`

The iOS response must say it is restricted and list only \`UG\`. Test a
signed Filament media preview while logged in: existing local, object-storage,
and TMDB artwork should render without FilePond remaining on “Loading.”

Filament now uses a signed same-origin preview route. Configure object-storage
CORS for \`https://portal.naraboxtv.com\` too if staff will later upload
directly to the object domain.

## Controlled asset migration later

Use Filament **Storage Targets → Test object storage** first. Keep
\`LARAVEL_ASSET_MIGRATION_QUEUE_ENABLED=false\` for manual work. Do not enable
\`naraboxtv-queue-asset-migration\` until a reviewed batch has explicitly been
queued.

\`\`\`bash
sudo -u smogcoders -H php artisan storage:migration-scan --dry-run --public-target=r2_nbx --private-target=r2_nbx
sudo -u smogcoders -H php artisan storage:migration-status RUN_ID
\`\`\`

Only after selected records are verified, enable the resolver and rebuild
Laravel configuration. Do not run cleanup until image and playback smoke tests
pass.
