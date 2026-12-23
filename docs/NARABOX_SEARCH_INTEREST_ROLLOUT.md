# Search interest rollout

Search interest records only deliberate selections of movies, shows or VJs returned by the search API. It does not record raw queries. A signed token in each result binds its entity type and ID and expires after 15 minutes. The collection only includes published, platform-visible catalogue entities, is recalculated at most every five minutes, and remains empty until at least three distinct pseudonymous IP signals selected the same entity in the current week. It is therefore a conservative indicator, not proof of unique people or protection against a determined distributed attacker. Requests are rate limited. Result selection still opens normally if analytics fails.

## Deploy

1. Confirm the normal secret Laravel `APP_KEY` is configured and consistent across application instances; rotating it invalidates outstanding tokens and changes viewer pseudonyms. Back up and deploy the Laravel code, then run the normal production migration workflow, including `2026_12_01_000100_create_search_interest_events_table.php`. Do not run test migrations on the production database. Verify `search_interest_events` exists and the `search_interest_unique` and `search_interest_ranking` indexes are present.
2. Ensure the normal Laravel scheduler is running. Its daily `search-interest:prune` command removes weekly buckets older than the current and previous two weeks. Without a working scheduler those records will accumulate.
3. Deploy clients. A client must forward `search_selection_type` and `search_selection_token` from a search result to `POST /api/v1/search/selections` with the entity ID. Do not record recommendation or popular-shelf clicks. `GET /api/v1/search/popular` is empty until the threshold is reached. Clients should hide the section on empty or failed responses.
4. Verify a genuine search result opens, missing/expired/tampered tokens are ignored, and multiple searches from one network do not manufacture a ranking. A three-signal minimum can take significant time to reach, especially for viewers sharing a network.

Deploying code before the migration is safe: with a valid request, selection recording is a no-op and the popular endpoint returns an empty list while the table is absent. The scheduler also skips pruning if the table is absent. Schema availability is cached for 30 seconds; immediately after migration allow that cache to expire. Existing clients continue using the search endpoint without submitting analytics.

## Privacy and retention

Only entity type, entity ID, week, timestamp and an HMAC of the request IP under the application key are stored. Neither the IP, account ID nor the user's query is stored in this table. The week is included in the HMAC input to limit linkage across weeks. Cache entries contain entity IDs and types, not user queries. The IP-derived signal can undercount multiple people on one network and should be treated as pseudonymous data. Configure trusted proxies correctly or all viewers may appear to originate from the same proxy. Never publish individual event rows.

## Rollback

Disable the callers or deploy the preceding client versions first; existing search and navigation are independent of analytics. Roll back the migration only through the established migration process after deciding that the stored aggregates can be deleted. Rolling back this migration drops the table and its indexes permanently. Do not use `migrate:rollback` blindly when unrelated migrations have also been deployed. With the table absent the current endpoints safely return no data, and the scheduled prune skips it.

## Verification and known limits

Tests must use a disposable, isolated database. `SearchInterestTest` covers tokens, missing schema, deduplication, thresholding and visibility. `SearchRelevanceTest` covers title relevance, VJs and hidden catalogue entries. The existing broad substring/description search uses leading-wildcard predicates; the production catalogue's title columns currently lack indexes that would accelerate these predicates. The bounded ranking candidate count reduces response work but does not remove the underlying scan. Measure query plans and traffic before selecting a full-text or prefix-index strategy; do not add an unverified index and assume it accelerates `%term%`.

The Phase 5 isolated MySQL run of `SearchInterestTest` and `SearchRelevanceTest` passed 12 tests with 56 assertions. The disposable database was removed after the run; no migrations were applied to `naraboxt-lara`.
