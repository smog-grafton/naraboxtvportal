# NaraBox TV 2.0 discovery rollout

This increment improves home discovery without raising minimum device requirements or introducing a second recommendation datastore. It uses the existing catalog, VJ, watch-history, playback-session, genre, and episode data.

## Delivered behavior

- `GET /api/v1/discovery/recommendations?type=mixed|movie|tv_show&limit=1..30` provides a bounded content-based row for guests and signed-in viewers.
- Signed-in ranking weights recently watched genres first, then VJ, category, language, popularity, and freshness. A title completed at 95% or more is excluded.
- The response heading is `Recommended for {first name}` only when the account name is a safe human-like name. It never uses an email, phone number, or account handle.
- Recommendation responses are private for authenticated users, cache keys include the user ID and latest history mutation, and production cache life is 30 minutes. Guest results are generic and short-cacheable.
- Similar-title ranking now treats matching genre/theme/tags and release proximity as primary signals. A shared VJ is deliberately a weak secondary signal. Results are bounded, diversified, and cached for 15 minutes in production.
- Trending `now`, `week`, `month`, and `all_time` use rolling 24-hour, 7-day, 30-day, and all-time windows. Scores are based on qualified unique viewers, sessions, and bounded watch time. Compatibility alias `today` remains available for older clients.
- `recently_updated` TV sorting uses the latest published active episode, rather than the parent show's original publication date.

## Required rollout order

1. Deploy the Laravel release.
2. Run `php artisan migrate --force` during the normal production migration window. The included index adds `(user_id, last_watched_at)` to `watch_history`; it is additive and has not been run locally by this change.
3. Confirm `/api/v1/discovery/recommendations` returns visible published titles for an anonymous request and a test account.
4. Deploy the Next.js and Expo/TV clients. Older clients remain compatible because the changed fields and `today` trending period are additive.
5. Observe API latency, cache hit rate, client crashes, and focus/scroll-return behavior before widening any ranking weights or cache lifetimes.

## Client performance contract

- Do ranking on the server; clients only render the returned order.
- Home rows fetch on demand and use small bounded result counts.
- Native rails retain at most 80 list-restoration entries; an account change or sign-out clears them.
- Web navigation snapshots keep at most 60 entries and expire after six hours.
- TV rails restore the last selected card and offset after returning from a detail screen. This is intentionally lightweight—no global focus manager or background polling was introduced.

## Home ordering

The shared primary sequence is: Continue Watching (when applicable), Fresh on NaraBox TV, Free for You, Trending, Recommended for the viewer, Series to Start, and Recently Updated Series. Generic VJ-translated shelves are intentionally omitted; named VJ profiles, spotlights, and title attribution remain discoverable.

## Verification completed

- `TrendingApiTest`: 5 passing tests.
- `SimilarTitlesServiceTest`: 7 passing tests, including VJ-secondary and tag-based ranking cases.
- `RecommendationApiTest`: 3 passing tests, including privacy-safe headings and completed-title exclusion.
- PHP syntax checks passed for all changed backend files.
- Native TypeScript check completed without diagnostics.

The Next.js production build compiled and passed TypeScript, but final static-page collection currently fails because the local production `NEXT_PUBLIC_API_URL` is not a valid public HTTP(S) URL. Correct that deployment environment value, then rerun `npm run build`; this is configuration validation rather than a code workaround.
