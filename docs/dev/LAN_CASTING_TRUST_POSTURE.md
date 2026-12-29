# LAN casting trust posture — identity-free rendering and announced-device trust

**Status: POSTURE RECORD (no behavior change).** This page states the two
ratified residuals the devices review wave consolidated into one security-truth
disclosure: DLNA rendering carries no identity by protocol design, and LAN cast
devices are trusted from their announcement. It answers findings
`phlix-server-devices-044` and `phlix-server-devices-045` (step
`phlix-server__devices::S-devices-034`). Neither residual is an oversight being
newly discovered; both were ratified as accepted posture. This is the standing
disclosure the findings demanded, in the same register as
`PLUGIN_TRUST_MODEL.md`.

## Residual 1 — DLNA rendering is identity-free by design

UPnP/DLNA has no concept of credentials. On the wire a render request is a SOAP
`SetAVTransportURI` + `Play` from whatever host the description named — there is
no user, no token, no session handshake to authenticate
(`src/Dlna/DlnaServer.php`, `src/Dlna/AvTransport.php`). The server-side posture
follows from that:

- **The session row is the only trail.** When the server drives a remote
  renderer (the play-to rail, `src/Dlna/PlayToManager.php`), the durable
  server-side record is the `casting_sessions` row written through
  `Phlix\Casting\CastingSessionStore` (migration `111_casting_sessions.sql`) —
  one row per live cast, carrying session id, type, device id, owner user id
  and state; the row is the cross-worker truth. `PlayToManager::startSession()`
  fail-closes whenever the shared store is wired and the caller has no
  authenticated owner — with the register active there is no anonymous casting,
  because the row needs an owner. Without a store the manager is worker-local
  and no row is written at all.
- **There is no security-audit entry.** `AuditLogger` is deliberately absent
  from `src/Dlna/`, `src/Casting/` and `src/Discovery/`; casts are recorded as
  `LogChannels::DLNA` info lines. The byte path a renderer fetches,
  `/dlna/stream/{mediaItemId}`, is authless by construction behind the inbound
  IP allowlist (`src/Server/Http/Controllers/Dlna/DlnaStreamController.php`),
  so it contributes no identity either.
- **The optional per-start audit line is DECLINED.** The review wave offered a
  single `AuditLogger` call at cast start as the cheap upgrade to the trail.
  It is not implemented and is not scheduled: the ratified position is that the
  `casting_sessions` row plus the DLNA log channel are sufficient, and a second
  record of the same event in a second store adds a write-failure mode without
  adding a new fact. If the owner later rules otherwise, the hook point is
  `PlayToManager::startSession()`.

The browse-side consequence of the same posture — `dlna.cds_enabled` ships OFF
precisely because enabling it publishes the whole library to the LAN
unauthenticated, and parental controls structurally cannot apply (no user, so
no profile) — is recorded in full in `config/dlna.php` and is not restated here.

## Residual 2 — LAN devices are trusted from announcement

Discovery is announcement-based: SSDP for DLNA renderers, mDNS for Chromecast
and Roku (`src/Discovery/`). A device's identity is its `LOCATION`/address plus
the description document it serves. There is no mTLS, no pairing handshake, no
manufacturer certificate chain — UPnP was never designed with any of that, and
Phlix accepts it. The ratified boundary: **a device is trusted as far as the
wired/LAN boundary trusts the packet's source.** Anything that can send an
announcement datagram is already on the local network, and the local network is
the trust zone.

The concrete threat this leaves open:

- a LAN-resident attacker can announce a fake renderer and be handed the signed
  media URL when a cast starts (feeding finding `phlix-server-devices-028`,
  where those URLs are additionally logged at info level);
- a LAN-resident attacker can impersonate a Chromecast or Roku endpoint to
  absorb the redirect walks of the cast clients (findings
  `phlix-server-devices-002` / `-003`).

### In-group guards — what the wire actually enforces today

These narrow the spoofing surface; they do not close it, and closing it is not
what they are for.

- `Phlix\Dlna\DeviceRegistry` accepts an SSDP `LOCATION` only when its host is
  a literal IP equal to the source address of the announcement packet
  (`LanEndpointGuard::literalIpEqualsSource`), a LAN address, and not a refused
  class; the description fetch is status-bounded and size-capped
  (`LanEndpointGuard::MAX_RESPONSE_BYTES`).
- The live play-to rail pins every control URL to the `LOCATION` host the
  description was fetched from: `Phlix\Dlna\RendererDiscovery` refuses
  cross-authority service URLs (`LanEndpointGuard::sameHostAbsolute`), and
  `Phlix\Dlna\RendererControlClient` re-validates the endpoint through
  `isLanAddress` + `isRefusedAddress` before dialing.
- `CastApiClient` and `RokuEcpClient` bound every exchange with
  `LanEndpointGuard::FETCH_TIMEOUT_SECONDS` and the response-size cap.
- The remaining request-time gates named as this residual's mitigation —
  per-exchange host re-check against `LanEndpointGuard` and hard
  redirect-disabling (`follow_location=0` / `allow_redirects=false`) on both
  cast client rails — land with step `S-devices-002`, which is still open on
  the board as of this writing. Until it lands, the guards above are the whole
  of the mitigation; the finding's "gates in S-devices-002" wording is the
  plan, and this paragraph is the record of what is real.

A fake `LOCATION` must come from the announcing packet's own IP, and no control
URL can leave the LAN — but the device *behind* that IP is still trusted from
announcement alone. That remainder is the ratified residual.
