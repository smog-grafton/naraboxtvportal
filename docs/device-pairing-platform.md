# Device pairing platform — implementation and rollout

Implemented 3 October 2026 across `naraboxt-lara`, `narabox-next`, and `naraboxtv`. This report accompanies the research in `pair-device.md`.

## 1. Architecture

The existing `tv_devices`, `tv_device_codes`, Sanctum token families, `security_settings`, `subscription_plans`, and `playback_sessions` are extended. No second authentication system is introduced. The TV-prefixed API paths remain compatible with released clients; they now support phones and browsers too.

A pairing approval associates the challenge with an account. Only the new device, holding a separate random proof, can consume it and receive a fresh access/refresh pair. The approving phone's credentials never appear in the QR or the new device's response. Each session family has a `device_sessions` row bound to an account device.

## 2. Database migration and seeder

Backend migration: `database/migrations/2026_10_03_000100_extend_device_pairing_platform.php`.

- Retains existing TV device IDs and checkout relationships. Installation identifiers become unique within an account, so signing into another account on the same hardware cannot change ownership of the previous account's device.
- Adds device type and revocation time, and creates `device_sessions` with a UUID matching the existing Sanctum family identifier. Old token IDs can be imported without rewriting their credentials.
- Changes pairing expiry to `DATETIME`; polling must not extend expiry through MySQL's implicit timestamp behavior. Records the approving device.
- Adds five plan capabilities: pairing enabled, maximum linked devices, maximum concurrent streams, sharing enabled, and maximum shared members.
- Adds subscription groups and invited/active members with unique account membership and invitation expiry.
- Adds device session, subscription owner, and lease expiry to existing playback sessions.

`DeviceSettingsSeeder` uses `firstOrCreate`; rerunning it preserves administrator settings. It is included in `DatabaseSeeder`. Existing paid plans default to unlimited device/stream limits and sharing disabled. No paid-plan names, prices, membership allowances, or customer subscriptions are seeded or overwritten.

The migration and this seeder were applied to the **local `naraboxt-lara` database only**. Unrelated pending migrations were not run. Rollback refuses to restore the old global installation uniqueness if real multi-account records would collide; application rollback should retain the additive schema.

## 3. Backend files and routes

New services: `AccountDeviceService`, `DeviceAccessPolicy`, `DevicePairingService`, `DeviceSettings`, `PlaybackLeaseService`. New models: `DeviceSession`, `SubscriptionGroup`, `SubscriptionGroupMember`.

Controllers: new `DeviceController`, `SubscriptionSharingController`, `PlaybackLeaseController`; extended `TvController`, `AuthController`, `SubscriptionController`, `DashboardController`, `PlayerController`. Existing `MediaAccessService` now resolves eligible shared subscriptions. Existing `TvDevice`, `TvDeviceCode`, `SubscriptionPlan`, and `PlaybackSession` models have the additional fields/casts.

`TrackDeviceSession` imports authenticated legacy families on activity. `HandleCors` accepts existing platform headers and the new safe device metadata headers. `CleanupDeviceSessions` runs every five minutes through the existing scheduler, expiring pairing state, abandoned stream leases, and unaccepted invitations without logging users out.

Routes, relative to `/api/v1`:

| Operation | Route |
| --- | --- |
| Read global feature flags | `GET /devices/settings` |
| Inspect/import current device and list account devices | `GET /devices`, `POST /devices/register` |
| Rename / sign out selected device | `PATCH /devices/{id}`, `DELETE /devices/{id}` |
| Keep this device, sign out the others | `POST /devices/revoke-others` |
| Issue / inspect / approve / consume / cancel pairing | `POST /tv/auth/device-code` and `/inspect`, `/activate`, `/poll`, `/cancel` |
| Read sharing state | `GET /subscription-sharing` |
| Invite an existing account | `POST /subscription-sharing/invitations` |
| Accept / decline / leave / remove membership | `POST /subscription-sharing/{id}/accept`, `DELETE /subscription-sharing/{id}` |
| Renew / end a playback lease | `POST /playback/leases/{id}` with optional `ended: true` |

Authenticated routes use existing account-security middleware. Device and membership mutations are scoped to the account. Token IDs, raw installation identifiers, credentials, and IP addresses are excluded from the public device list.

## 4. Filament

**Settings → Devices & Pairing** (`DevicePairingSettings`) controls pairing, scanner visibility, web pairing, manual entry visibility, onboarding, device management, free-account limits, challenge lifetime, sharing, and enforcement flags. It uses the existing role permission registry. Approval confirmation is always required; there is no switch that silently approves scanned devices.

**Payment Management → Subscription Plans** (`SubscriptionPlanResource`) exposes the five plan fields. Empty device/stream limits mean unlimited; zero shared members means no sharing places. Plan API feature lists include configured device and sharing benefits, so existing web/mobile/TV plan cards display them.

Default free-account limits are two linked devices and one stream, but **device enforcement, stream enforcement, and subscription sharing are off by default**. The local database retains those safe rollout settings.

## 5. Web

`app/pair/page.tsx` and `app/pair/[code]/page.tsx` reuse the existing activation client. `/tv/pair` and `/tv/activate` continue working. Approval shows the device, code, and signed-in account before a button can approve it; the code survives Google/email authentication. An explicit “Open in the NaraBox app” link uses `naraboxtv://pair/CODE`.

`app/devices/page.tsx` now provides the device list, names, current-device marker, confirmed revocation, sign-out-others, and sharing invitations. The previous supported-device page remains at `/device-support`, including its footer link. Dashboard entry points and `components/PairingDiscovery.tsx` expose the feature, with persistent per-account dismissal and no repeated TV promotion after a television is connected.

Other changed files: `lib/api.ts`, `lib/device-types.ts`, `contexts/AuthContext.tsx`, `app/page.tsx`, `app/dashboard/DashboardClient.tsx`, `app/tv/activate/TVActivateClient.tsx`, `app/watch/[id]/PlayerClient.tsx`, `app/auth/callback/page.tsx`, `app/auth/bridge/page.tsx`, and private-route metadata layouts. Browser playback consumes server lease errors and presents device-management actions.

## 6. Native and TV

New routes: `app/pair/index.tsx`, `app/pair/[code].tsx`, `app/(auth)/pair.tsx`, `app/devices.tsx`. New pairing components: `PairDeviceScreen`, `PairScanner`, `PairingDiscovery`; new API module `src/api/devices.ts`, parser `src/lib/pairingCode.ts`, and `src/hooks/usePlaybackLease.ts`.

Login offers “Pair with another device” on phones. Registration, email verification, and phone OTP preserve a safe `/pair/CODE` return route. Profile and TV Profile link to pairing/device management; Home offers dismissible discovery. `TvPairPage` displays a compact QR, eight-digit code, expiry, refresh, and manual login. TV challenge requests wait for launch completion, pause polling in the background, and cancel when navigation leaves pairing. Phone code display has equivalent bounded polling and cancellation.

Other modified files include native API types/player/TV/client modules, `clientIdentity`, `app/tv.tsx`, `app/watch/[id].tsx`, auth screens, tabs/profile screens, `TvProfilePage`, and the small completion subscription in `launchSession`.

## 7. Authentication and session behavior

The established hourly access-token and durable refresh-token policy remains configurable. Refresh rotates only its own family. Normal logout revokes the current installation's sessions and frees its device slot; selected-device revocation does the same. Sign out others also removes legacy tokens that have not yet been imported. Password change/reset retains the existing all-device revocation behavior, marks device/session/stream records consistently, and cancels unconsumed pairing approvals and browser handoffs so they cannot mint credentials afterward.

Legacy access tokens continue working and are imported lazily. Headers cannot rebind an existing session to a different device. Existing over-limit installations are grandfathered; a downgrade blocks adding a device rather than randomly invalidating existing sessions.

Google's browser callback previously minted an unbound legacy token directly. It now uses the existing hashed, short-lived web handoff token; browser consumption is transactional and single-use, then issues an independent device-bound access/refresh family. Existing callback tokens remain accepted by the web during rollout.

## 8. Entitlements and sharing

A direct active subscription takes precedence. An accepted membership can resolve the owner's currently active, sharing-enabled plan. Invitations last seven days and must be accepted from the invited account. Members cannot re-share another owner's subscription. A downgrade retains records but suspends excess members in join order. Expiry, renewal, disabling sharing, and removal are evaluated live; none require account logout.

Members share only subscription access. Purchases/rentals, histories, watchlists, and credentials stay on their respective accounts. All devices on the same account use its existing purchases/rentals. Legacy subscriptions and valid manual paid grants keep their previous access; unconfigured legacy grants retain unlimited device/stream allowances until assigned a modern plan.

Stream slots belong to the subscription owner, including accepted members. Device slots are per account. Each playback start gets a lease; starting another playback in that session ends its previous lease. Heartbeats renew the exact lease, so cleanup from an older screen cannot terminate a newer playback. Default heartbeat is 30 seconds, with a 120-second expiry; crashes/force-closes therefore release slots automatically. Heartbeats recheck entitlement and account/device ownership. Authentication stays valid when paid access expires.

## 9. Pairing and security

New codes are eight numeric digits, backed by an independent random 80-character proof stored only as a SHA-256 hash. Old six-character codes are still understood. QR contents include only the HTTPS confirmation URL and human code, never account credentials or the private polling proof. Challenge consumption and refresh rotation use transactions and locks; device/stream limits are checked under an account/owner lock, including another capacity check at completion.

Public issue, inspect, approval, poll, cancellation, and invite routes are throttled. Pending polls enforce a minimum interval. Codes are short-lived, single-use, explicitly confirmed, and cancellable. The scanner accepts only NaraBox HTTPS pairing links or valid manual codes; it rejects lookalike hosts, arbitrary URLs, credentials, unexpected ports, and invalid payloads.

Pair approval is an authenticated JSON POST through the existing bearer transport, never a GET side effect. Error responses include stable codes such as `PAIRING_CODE_EXPIRED`, `PAIRING_ALREADY_USED`, `DEVICE_LIMIT_REACHED`, `DEVICE_REVOKED`, `CONCURRENT_STREAM_LIMIT`, and `SHARED_MEMBER_LIMIT_REACHED`. Diagnostics record safe IDs, outcomes, platform, and limit values, not proofs or credentials.

## 10. Deployment and compatibility

1. Review the feature changes alongside the substantial pre-existing work in all three working trees. No broad reset, database refresh, unrelated seeders, or mass token deletion was performed.
2. Deploy the web pairing routes and backend as a coordinated release so newly generated `/pair/CODE` links have a destination. Retain the existing TV route aliases.
3. Apply the additive migration after the project's existing prerequisites, then run only the settings seeder:
   ```sh
   php artisan migrate --path=database/migrations/2026_10_03_000100_extend_device_pairing_platform.php --force
   php artisan db:seed --class=DeviceSettingsSeeder --force
   php artisan optimize:clear
   ```
4. Keep the existing scheduler running; `devices:cleanup` is scheduled every five minutes. Do not run `migrate:fresh` on a customer database.
5. Release the native app with the camera module included in a new native build; a JavaScript-only update cannot add a native camera module. Regenerate native targets through the project's documented Expo build workflow; existing local generated Android/iOS folders were not deleted.
6. Observe registration, pairing, and playback with enforcement off. Configure real plan values in Filament. Old clients have no lease heartbeat, so use the existing platform version-policy controls and complete client adoption before enabling stream limits. Enable sharing only after assigning appropriate sharing places to actual plans.
7. To reverse rollout, disable enforcement/sharing/pairing controls as needed and retain the additive tables and credentials. Do not wipe token tables.

Verified HTTPS Universal/App Links are not provisioned here: Android requires the actual Play signing certificate and Apple requires the correct team association. The HTTPS web fallback and explicit custom-scheme app link work without inventing these credentials.

## 11. TV performance precautions

The root `NaraboxLaunchGate` focus fix, TV null-safety postinstall patch, startup Crashlytics diagnostics, and R8 optimization plugin remain in place. No root `TVFocusGuideView autoFocus` was reintroduced. Pairing waits for the gate's existing completion signal. The scanner is dynamically imported only on the phone pairing screen after the user selects scanning; TV never renders it. Camera permission is requested on demand, and Android camera hardware remains optional in the generated manifest.

QR images use the existing small SVG component and responsive TV sizing. No large bitmaps, WebViews, global camera providers, or animated QR backgrounds were added. Polling uses one timer, stops after completion/expiry/cancellation, and pauses when backgrounded.

## 12. Automated tests

`tests/Feature/DevicePairingPlatformTest.php` adds coverage for stable registration, header/body rebinding prevention, proof hashing, unauthorized approval, replay, invalid/expired/cancelled codes, poll rate limits, ownership isolation, independent refresh/logout, revocation, legacy import, limits/upgrade/downgrade, same-account paid access, sharing consent/capacity/expiry/removal, shared stream pools, stale cleanup, exact playback lease ownership, browser handoff replay, player manifest enforcement, admin permissions, persistent renaming, and idempotent settings seeding.

The selected backend regression suite also covers existing authentication, Apple/Google sign-in, downloads, TV account/profile behavior, and legacy entitlements. Native `tests/pairing.test.ts` covers QR validation and launch completion; existing stability, motion, and catalogue-policy tests are included.

## 13. Validation and scope

| Check | Result |
| --- | --- |
| Backend regression suite | **57 passed, 363 assertions**; dedicated `naraboxt_lara_testing` database |
| Native pairing, stability, motion, catalogue tests | **23 passed** |
| Native TypeScript | Passed |
| Android and iOS Metro/Hermes production exports | Passed for both platforms |
| Expo native config introspection | Passed; camera optional on Android, on-demand iOS camera permission, versions verified |
| Next.js production build and TypeScript | Passed; 62 static pages generated, standalone output prepared |
| Targeted web ESLint | Passed for new screens/types/layouts, discovery, and the activation client |
| Backend formatting and changed-file whitespace | Passed |
| Chrome phone viewport integration check | Passed at **375 × 667**, using a mocked API: confirmation visible without scrolling, explicit approval, guest login retaining the code, listing/renaming devices, confirmed revocation; no browser runtime errors |
| Local database | Additive migration marked **Ran**; settings seeder rerun safely, enforcement and sharing remain off |
| Native signed release / physical TV tests | Not run; no device attached to `adb` |

Builds use Node 22.12.0. The first web build correctly rejected local-only production API URLs; validation then supplied the documented public HTTPS build URLs without editing `.env`.

Lease enforcement covers authenticated movie/series playback through the existing player API and the updated web/native players. Anonymous free playback and public/external live-stream URLs retain their existing access model. This is account/playback coordination, not DRM: already-issued public media URLs cannot be cryptographically withdrawn without separate CDN/segment authorization. No claim is made that older applications or arbitrary external media players implement the new heartbeat protocol.

## 14. Versioning

Expo/package version **1.5.0**, Android version code **24**, iOS build **14**. Previous hotfix values 1.4.20 / 23 / 13 are not lowered. These are release configuration values; no store submission or production deployment was performed.

## 15. Physical-device release checks

No Android device was attached to `adb` during implementation. Before promotion, install the native release build on a Sony Bravia and TCL, plus an Android phone and iPhone/iPad. Verify cold launch, D-pad focus through QR refresh/direct login/back navigation, pairing while foregrounding/backgrounding, camera denial/manual fallback, two TVs paired from one phone, independent refresh/logout, revocation while playing, subscription expiry, and stream recovery after force-close. Inspect Crashlytics/logcat for the original focus exception and for low-memory failures. JS bundles and source tests cannot establish native hardware stability or signed-release R8 behavior.

Protocol reference: [OAuth device authorization grant, RFC 8628](https://www.rfc-editor.org/rfc/rfc8628.html). Scanner API: [Expo Camera SDK 54](https://docs.expo.dev/versions/v54.0.0/sdk/camera/).
