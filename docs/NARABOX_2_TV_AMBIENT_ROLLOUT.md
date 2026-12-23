# NaraBox TV Ambient: TV home rollout

## API behavior

`GET /api/v1/tv/home` retains its existing rails, order, limits, access information and `subtitle` semantics. Movie and series cards now additionally expose `vj_id` and `vj_name` from their existing VJ relationship; both are null when there is no series- or movie-level VJ. The legacy subtitle can still contain a media-library name and must not be presented as verified VJ attribution. The relationship is already eager-loaded, so the additions do not require a query per card. Series-level attribution does not establish an episode-specific translator.

The hero, VJ highlights and free-content rails now apply the same active, platform-visibility and publication rules as the existing trending movie and series rails. A legacy null `content_status` remains allowed for compatibility with those rails. The hero applies eligibility before its existing eight-item limit, avoiding an empty hero when earlier slides are unavailable. This is a deliberate visibility correction: removed or unpublished titles that previously appeared in these collections no longer do so. Existing Continue Watching behavior is unchanged and is never used for Ambient.

The response advertises `meta.ambient_published_rails: true`. A compatible TV client may then combine hero, `trending-movies`, `series-spotlight`, `vj-dub-highlights` and `free-to-watch` for Ambient. With an older server that omits the flag, the new client only uses `trending-movies` and `series-spotlight`. Older clients ignore the additive fields. Ambient does not expose viewing history and makes no additional requests; it interleaves and deduplicates the cached public items.

## Release and rollback

1. Deploy the backend code using the normal application release process. These changes require **no schema migration** or new infrastructure.
2. Check a guest `/api/v1/tv/home` response and a signed-in response: the capability flag is present; hero and affected rails contain only active, published and platform-eligible titles; VJ fields match verified relationships; and access fields remain correct. Also exercise a restricted-platform request where that policy is enabled.
3. Deploy the TV client. Check that a TV using a pre-change backend falls back to the two previously safe rails, and that a newer backend contributes eligible featured, VJ and free content. Confirm Ambient is disabled during sensitive workflows and that waking it restores the prior selection.
4. Monitor API latency, errors, TV crashes, network use, focus restoration and memory on representative devices. The feature does not add server polling, ranking or a new datastore.

Roll back the client through the normal app release process if the remote or device behavior regresses. Backend rollback removes the capability flag; the updated client then automatically returns to the two older safe rails. Backend rollback restores the earlier hero, VJ and free-rail visibility behavior, so verify the operational implications of doing so.

## Verification and limits

- `php artisan test tests/Feature/TvHomeAmbientTest.php`: 2 tests, 25 assertions passed. The test uses transactions against the existing dedicated test database and does not migrate or truncate it. It covers published/inactive filtering, hero eligibility before the limit, restricted-platform filtering, verified VJ versus media-library attribution and access fields.
- `node --experimental-strip-types --test tests/tv-ambient.test.ts`: 5 tests passed, including old-server fallback, approved extra rails and exclusion of viewing history.
- PHP syntax checks passed for the changed controller and test.
- Physical-TV and emulator verification of focus, the wake-input guard, accessibility and resource use remains required. No device performance measurements are claimed here.

Published flags and platform policy are applied as represented by the existing catalogue models; a separate maturity-rating policy was not found in this contract. Explicit episode-level VJ metadata and fresh-release sources beyond the existing cached home response are not added by this change.
