# Payment and entitlement overhaul

## Discovery report

The original implementation had four confirmed consistency defects:

1. A subscription renewal used the previous expiry as both the new start and the new expiry base. This discarded the original entitlement start and made one valid renewal appear to have begun in the future.
2. `user_subscriptions`, legacy `subscriptions`, and `users.plan*` could each make an authorization decision. `AuthController` and `DashboardController` also changed legacy values during ordinary reads.
3. A retry relationship was treated as proof of a duplicate debit. This could discard a real second successful payment.
4. Payment security tested a separate “active” query before its distributed lock. That query ignored `started_at`, while playback did not.

The existing lifecycle, provider reconciliation jobs, Redis locking, media access policy, playback leases, device sharing, revenue allocation, and the recent media-storage recovery changes were retained. No incident IDs or production customer data are present in this implementation or its tests.

## Implemented changes

- `SubscriptionEntitlementService` is the authoritative subscription resolver and writer. Its response contains `has_active_subscription`, subscription/plan IDs, plan name, entitlement source, effective status, exact ISO timestamps, sharing state, pending-payment state, and a reason code.
- `UserSubscription::isActive()` now requires eligible status, `started_at <= now`, and `expires_at > now`.
- Successful subscription payments are serialized by locking the parent user row, including the first-payment case where no subscription row exists. Each payment has one immutable `subscription_entitlement_operations` record.
- Same-plan renewals preserve `started_at` and add the plan's configured `duration_days` to the prior expiry. Independent daily payments therefore provide two continuous days.
- A different plan purchased during active access creates a consecutive `SCHEDULED` period. It does not replace current paid plan, device, or sharing rights. Multiple scheduled changes are appended in order.
- Repeated callbacks are idempotent per payment transaction. Retry linkage no longer discards a second verified subscription debit. A second permanent-purchase debit is retained as `requires_review`, rather than falsely completed.
- Administrative grants are first-class, non-financial records. They do not create fake transactions or revenue. Revocation only rolls back a grant if it is still the tail of that entitlement; later paid time is left untouched.
- Profile, dashboard, TV account payloads, device access, media access, and entitlement snapshots use the resolver. Reads no longer expire records or overwrite legacy projections. Existing wire fields remain, with richer `entitlement` fields added.
- Payment initiation now uses the idempotency key before entitlement/cooldown checks, returns the existing intent for an equivalent request, rejects conflicting key reuse, and locks by key. New-account thresholds count allowed initiation attempts only and honour the runtime automatic-restriction setting.
- The Users Filament resource no longer directly edits `plan`, `plan_status`, or `renewal_date`. It includes an audited Grant subscription action and a read-only playback diagnostic using the production `MediaAccessService`; it does not create leases, credentials, or provider calls.
- Due scheduled periods are promoted every minute. The resolver also recognizes a due scheduled record immediately, avoiding a playback gap if a scheduler invocation is late.
- `payments:audit-fulfillment` is a bounded, dry-run-first historical audit. Even in explicit apply mode it writes only auditable metadata for proven fulfilment and never replays access, messages, allocations, or historical timestamps.

## Files and migration

Primary additions:

- `app/Services/SubscriptionEntitlementService.php`
- `app/Models/SubscriptionGrant.php`
- `app/Models/SubscriptionEntitlementOperation.php`
- `app/Console/Commands/AuditPaymentFulfillment.php`
- `database/migrations/2026_12_09_000100_add_entitlement_ledger_operations.php`
- `tests/Feature/SubscriptionEntitlementIntegrityTest.php`

The additive migration:

- adds `SCHEDULED` and `REVOKED` ledger statuses and entitlement-origin/grant columns;
- creates `subscription_grants` and `subscription_entitlement_operations`;
- adds payment-operation uniqueness and effective-lookup indexes;
- has guards for resumable application after a partial migration attempt.

It does not delete transactions, modify amounts, or backfill historical access. Back up the database before any production migration as normal. Rollback removes the new tables/columns only after converting new status values to legacy-compatible values; use it only if no new grant history must be retained.

## API and client compatibility

Existing `plan`, `planStatus`, `renewalDate`, pending-payment and playback responses are retained. New account responses add an `entitlement` object. `/me/entitlements` adds subscription ID, status, plan name, start timestamp, sharing flag, and reason code. Responses remain private/no-store.

The current React Native/Android TV client already uses the private entitlement snapshot, refreshes it after foreground/resume and payment flows, and guards account changes against stale responses. It requires no release for backend fixes. A later app release may surface `SCHEDULED` status explicitly in subscription UI; deployed clients continue receiving compatible legacy fields. The Next.js client requires no entitlement cache change because authenticated access endpoints already send `private, no-store`.

## Runtime requirements

Keep the independent `naraboxtv-scheduler` timer and the `naraboxtv-queue-payments` / `naraboxtv-queue-legacy-payments` critical-payment workers enabled. No queue topology change is required. The scheduler now executes `subscriptions:expire` every minute as well as the existing payment reconciliation commands.

New configuration:

```env
NEW_ACCOUNT_PAYMENT_COOLDOWN_SECONDS=300
```

Persistent restrictions still require `automatic_payment_restriction_enabled` in runtime security settings. Rate limits, protected payer rules, payer-enumeration detection, and account restrictions remain enabled.

## Tests and measured checks

Executed against the isolated `naraboxt_lara_testing` database after a clean test-schema migration:

```text
SubscriptionEntitlementIntegrityTest + EntitlementResolutionTest + PaymentLifecycleTest + SecurityIncidentProtectionTest + TvAccountExperienceTest: 31 passed, 128 assertions, 9.65s
```

The integrity test covers two independent daily debits, duplicate delivery, scheduled plan changes, future entitlement denial, and complimentary grants. A multi-process concurrency benchmark was not run in this workstation session; it remains a required pre-campaign deployment verification. Do not infer production capacity from these functional timings.

The complete suite was also started. Its first remaining failure is unrelated to this change: `SeoImageUrlTest` expects a portal `/storage` URL while the existing object-storage resolver returns the current `nbxgen.naraboxtv.com` public URL. That expectation should be reconciled with the already-applied object-storage publication policy before treating the full unrelated suite as green.

## Historical reconciliation

Run first in read-only mode and retain the output:

```bash
php artisan payments:audit-fulfillment --dry-run --from='2025-12-01' --to='2026-08-24' --limit=250
php artisan payments:audit-fulfillment --dry-run --user-id=123 --transaction-id=456
```

Only after support has reviewed classifications may proven records receive audit metadata:

```bash
php artisan payments:audit-fulfillment --apply --confirm --fulfillment-status=granted --limit=100
```

This command intentionally does not grant time, populate `access_granted_at`, notify customers, allocate revenue, or change expired/future historical subscriptions. `CONFIRMED_SUCCESS_UNFULFILLED`, ambiguous history, missing provider evidence, and duplicate-debit rows require an authorized human decision.

## Production deployment (operator runbook)

Do not run these commands until the release and database backup have been reviewed:

```bash
cd /home/smogcoders/web/portal.naraboxtv.com/public_html
php artisan down --render='errors::503' --retry=60
php artisan migrate --force
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan queue:restart
sudo systemctl restart naraboxtv-queue-payments naraboxtv-queue-legacy-payments
sudo systemctl restart naraboxtv-scheduler
php artisan up
```

Use `restart`, not a Redis flush, and do not replay quarantined jobs. Verify:

```bash
php artisan about
php artisan schedule:list | grep subscriptions:expire
php artisan payments:audit-fulfillment --dry-run --limit=20
php artisan entitlement:inspect <synthetic-user-id> MOVIE <synthetic-movie-id>
sudo systemctl status naraboxtv-scheduler naraboxtv-queue-payments --no-pager
```

Then create a synthetic test user and verify: first subscription, same-plan extension, future scheduled plan change, an administrative compensation grant, idempotent initiation replay, provider callback replay, dashboard, mobile/TV entitlement snapshot, and playback authorization. Do not use a real payer number or card for this verification.

If rollback is required before new entitlement operations are created, put the application in maintenance mode, stop only the payment workers, run `php artisan migrate:rollback --step=1 --force`, restore the previous application release, clear/rebuild caches, restart the named workers and scheduler, then bring the application back up. If grants or operations were created, restore from the verified pre-deploy backup or perform a forward repair instead; do not delete financial or grant history to force a rollback.

## Remaining operational limits

Provider-specific idempotency headers and lookup behavior remain provider adapters' responsibility; the local intent lock and database uniqueness protect Narabox regardless. The Filament inspector provides the same subscription/media policy and a safe read-only diagnostic, but it does not yet render a full visual payment/provider timeline or perform account merges. Those support enhancements can be layered on the durable grant and operation history without introducing another entitlement authority.
