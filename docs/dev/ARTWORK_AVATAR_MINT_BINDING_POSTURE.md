# Artwork/avatar signed-URL mint binding posture

**Status: POSTURE RECORD (no behavior change).** Step
`phlix-server__http::S-http-035` resolves finding `phlix-server-http-050`: the
artwork and avatar signed-URL mints — `ArtworkStorage::url()` and
`AvatarStorage::url()` — call `SignedUrl::mint()` with no profile id, so they
produce pid-less (unbound) tokens, unlike the bound mints in
`TranscodeController::start()`/`status()`. This page records why that is
deliberate, and the migration path that stays open if the posture is ever
revisited.

## The comparison — what binding buys the stream URLs

`TranscodeController` binds every HLS/DASH URL it mints
(`src/Server/Http/Controllers/TranscodeController.php`, `start()` and
`status()`): `$signer->mint($url, null, null, $profileId)` with
`$profileId = $request->gatedProfileId ?? RequestContext::getProfileId()`.

- The `pid` is folded into the HMAC message (`SignedUrl::signature()`), so the
  token cannot be replayed under another `pid`, or with the `pid` stripped —
  both change the signed bytes and fail `verify()`.
- A later segment request carries no session; the global gate reads the
  token's `pid` and applies THAT profile's schedule window
  (`AccessScheduleMiddleware::denyForSignedRequest()`).

Binding exists there because the signed URL is the ONLY authorisation for the
content stream itself, and the schedule/cap regime is per-profile.

## Why the artwork/avatar mints stay unbound

1. **Artwork tokens are minted at scan time, not request time.**
   `LibraryMetadataMatcher` calls `ArtworkStorage::url()` during metadata
   enrichment and the signed URL is STORED VERBATIM in
   `media_items.metadata_json` — at that moment there is no user, session or
   profile to bind to. Response-time freshness is handled by the static
   exit-point re-mint `SignedUrl::refreshArtworkUrl()` (run by
   `MediaItemShaper`, `WebPortalRouter`, `CollectionService` and
   `MediaPosterController` on the way out), which is likewise profile-free by
   construction — the same shaped URL leaves for every member.
2. **An avatar is an account-level resource.** `AvatarStorage` keys files
   `<userId>.jpg`; one user's avatar is the same image under every profile of
   the account. A `pid` would bind the URL to a profile the resource does not
   belong to, and would break sibling profiles' caches for no privacy gain.
3. **This asset family carries no per-profile authorisation of its own.**
   Posters, title logos and avatars are library images, not playable content.
   Which items a profile may SEE is decided upstream: the rating gate filters
   over-cap items out of the shaped payloads that carry the URLs, so a capped
   profile is never handed the over-cap poster URL in the first place. The
   signature binds the ITEM — `canonicalResource()` strips the query, so one
   token covers every `size` variant of the item it was minted for and never
   another item (measured and documented at
   `PreRouterFastPaths::serveArtwork()`).
4. **Session requests are profile-checked on the rails anyway.** Both rails
   (`PreRouterFastPaths::serveUserAvatar()`, `serveArtwork()`) hold a resolved
   session to its profile's schedule window (`scheduleDenial()`) BEFORE any
   bytes are read. The unbound leg is only the session-less `<img>` request
   authenticated by the token itself — exactly the case the mint exists for.

## The accepted residual

A pid-less artwork/avatar token is valid for whoever holds it until `exp`
(default TTL 6 h, `SignedUrl::DEFAULT_TTL`). That is the same legacy posture
finding `phlix-server-http-051` records for stream tokens, on a lower-stakes
asset family: these tokens gate library images, and item-level exposure is
bounded by the emission-side rating-gate filtering above.

## Zero-breakage rollout if the posture is ever reversed

The verification side is ALREADY dual-mode. Both
`ArtworkByteResponder::rejectUnlessSigned()` (the rails' inline guard, shared
by the avatar/artwork/people-photo legs) and `SignedUrlMiddleware` read `pid`
from the query and pass it into `SignedUrl::verify()`, and `signature()`
without a `pid` is byte-identical to the pre-binding scheme. So a future bound
mint rolls out with the rails accepting BOTH legacy and bound sigs during the
TTL: no in-flight URL breaks, and no version bump is needed to invalidate the
old set.
