# Accepted blocking-I/O exceptions

The house rule is *"all new I/O in the resident worker must be async/non-blocking"*.
This file is the **complete, closed register of the exceptions to it**. An
exception is only legitimate if it is:

1. **Named** — listed here, with the exact file and symbol.
2. **Bounded** — an enforced timeout, with the setting named and the bound
   *measured firing*, not assumed.
3. **Blast-radius costed** — how much of the service stalls, and for how long.

An "accepted exception" with no enforced timeout is not bounded; it is an
unbounded stall with a comment next to it. If you cannot show the bound firing,
the call does not belong on this list — move it off the event loop.

## Blast radius, once

`start.php` sets `$httpWorker->count = $httpListen['workerCount']` (default
14, via `ListenEndpoints`). Workerman/Swoole runs many coroutines per worker
process, so a blocking syscall freezes **every connection that worker is
currently serving**, not just the caller's — one worker is ~1/14 of HTTP
capacity. The WS worker (`start.php`, `$wsWorker->count = 1`), the
hub-heartbeat worker (`$hubHeartbeatWorker`), the background-timer worker
(`$backgroundTimerWorker`) and the relay-tunnel worker (`$relayTunnelWorker`)
are all `count = 1`, so a stall there is a 100% outage of that subsystem.
Exceptions 1–7 are all HTTP-side; Exception 8 was the first resident exception
in this register, and it was placed on its **own** dedicated `count = 1`
worker (`phlix-natpmp-maintenance`, `start.php`) precisely so its stall
costs nothing outside the NAT-PMP maintenance subsystem. Exceptions 9 and 10
are contained the same way, on the `count = 1` background-timers fork and the
`count = 1` `library-scan` managed worker respectively.

---

## Exception 1 — LDAP bind/search (`ext-ldap`)

| | |
|---|---|
| Site | `src/Plugins/Ldap/LdapConnection.php` — `createConnection()`, `createUserConnection()` |
| Reached from | `AuthManager::loginWithProvider()` (public login path, behind the per-IP brute-force throttle) and `POST /api/v1/admin/auth-providers/ldap/test` (`LdapAdminController::testConnection`) |
| Why it cannot be async | LdapRecord sits on `ext-ldap`, i.e. OpenLDAP's own C socket handling. **No Swoole runtime hook covers it — not even `SWOOLE_HOOK_ALL`.** There is no drop-in async LDAP client for PHP. |
| Bound | `timeout: 5` → `LDAP_OPT_NETWORK_TIMEOUT` (TCP connect) **and** `options[LDAP_OPT_TIMEOUT] = 5` (bind/search result wait). Constants: `LdapConnection::NETWORK_TIMEOUT_SECONDS`, `LdapConnection::OPERATION_TIMEOUT_SECONDS`. |
| Cost | ≤5 s of one HTTP worker per LDAP operation; ~10 s for a whole failed login (the chain issues two operations before short-circuiting). |

### The bound did not exist before S44-b

`LDAP_OPT_NETWORK_TIMEOUT` bounds the TCP *connect* only. Against a server that
accepts the connection and then never answers — a hung or half-open directory,
the common real failure — the operation wait was **unbounded**.

Measured against a TCP-accepting, never-answering listener on 127.0.0.1, in a
real Workerman worker under the Swoole event loop, with a sibling coroutine
appending a timestamp every 100 ms:

```text
# BEFORE (LDAP_OPT_NETWORK_TIMEOUT only)
tick t=102ms  ... tick t=919ms          <- 9 baseline ticks, scheduler healthy
LDAP-START t=1001ms withOpt=no
<no further ticks, no LDAP-END — killed at 30 s>

# AFTER (options[LDAP_OPT_TIMEOUT] = 5)
tick t=102ms  ... tick t=920ms
LDAP-START t=1001ms withOpt=yes
LDAP-END   t=6046ms took=5043ms LdapRecord\LdapRecordException: ldap_start_tls(): Unable to start TLS: Timed out
tick t=6046ms                            <- scheduler resumes immediately
```

Standalone (no worker), the pre-fix `LdapConnection::testConnection()`,
`findUserDn()` and `authenticate()` each ran >300 s without returning. Post-fix:
`testConnection()` 5 031 ms, `findUserDn()` 10 041 ms (it retries via
`searchForUserDn()` when a service bind DN is set → 2 operations),
`authenticate()` 10 039 ms, and the full `LdapProvider::authenticate()` login
chain 10 037 ms.

`LDAP_OPT_TIMEOUT` is passed through the `options` config key deliberately:
`LdapRecord\Connection::configure()` uses `options` as the **base** of an
`array_replace()` and only overrides `LDAP_OPT_PROTOCOL_VERSION`,
`LDAP_OPT_NETWORK_TIMEOUT` and `LDAP_OPT_REFERRALS`, so this key survives.

Regression guard: `tests/Unit/Plugins/Ldap/LdapConnectionTimeoutTest.php`.

---

## Exception 2 — https fetches routed to cURL by `EventLoopTls`

| | |
|---|---|
| Site | `src/Common/Http/EventLoopTls.php::requiresBlockingCurl()` and the `requestCurl()` fallback in `src/Plugins/OAuth2/OAuth2HttpClient.php` (inherited by `OidcHttpClient`), plus the same fallback in `Hub\HttpClient`, `Trakt\HttpClient`, `WebhookHttpClient`, `MetadataHttpClient`, `ArtworkStorage`, `S3Client`, `PluginCatalogService` |
| Why it exists | Client-side TLS under `Workerman\Events\Swoole` stalls after the handshake: the adapter epolls the raw fd and never sees bytes OpenSSL has already buffered, so every async https request dies on a read timeout. |
| Bound | `CURLOPT_TIMEOUT`, from the client's own `$timeout` (10 s default for `OidcHttpClient`/`OAuth2HttpClient`). `CURLOPT_CONNECTTIMEOUT` is set too but is a narrower duplicate — see below. |
| Cost | **≤10 s of one of the 14 HTTP workers**, on a control-plane call. Every coroutine on that process is frozen for the duration, not just the caller's connection. |
| Aggregate bound | `MetadataHttpClient::getResult()` (S-server-metadata-01, findings phlix-server-metadata-001/007) additionally caps the SUM of its retry-loop waits — jittered backoffs plus any provider `Retry-After` credit — at `RETRY_WALL_BUDGET_MS` (30 s): once the next planned wait would cross it, the loop returns the terminal failure without sleeping, so the ≤10 s per-fetch rows above can no longer stack into a worst-case ~62 s stall. |

### Why the cost is stated as a stall when it currently is not one

Measured in a real worker today, this fetch does **not** freeze the process: a
sibling coroutine ticking every 100 ms recorded **99 of an expected 100** ticks
across a 10 s https fetch, in both the `onWorkerStart` coroutine and a child
coroutine created after the hook re-assert. Control in the same worker: a plain
http URL takes the async branch, 3 012 ms, 30 ticks, HTTP 200.

That yield is **not a design property and must not be relied on.** It happens
because the curated hook allowlist is not actually in force in the worker, which
is a latent defect, not a feature. When it is fixed, this call becomes a genuine
10 s freeze — so the register states the stall, and the guard bounds it.

### The curated hook mask does not reach the worker

This is a separate and larger issue than S44-b (see "The bound did not exist before S44-b" above); it is recorded here because it is
the only reason Exception 2 is currently cheap.

`start.php` installs the curated allowlist (`SwooleRuntime::resolveHookFlags()`,
0x42fe, `SWOOLE_HOOK_NATIVE_CURL` absent) in the master. Per worker,
`Workerman\Events\Swoole::__construct()`
(`vendor/workerman/workerman/src/Events/Swoole.php:59`) runs
`Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL])` and clobbers it. `start.php`
already anticipates this — `$applyCuratedCoroutineHooks()` re-asserts
the curated mask at the top of every `onWorkerStart`. (Coords rotated
2026-11-10 against this tip: closure `start.php:244-252`, seven arms at `:304`,
`:727`, `:962`, `:1027`, `:1094`, `:1297`, `:1614`; the pre-rotation citation
pointed at the closure at `:148-152` with six arms `:172`, `:549`, `:714`,
`:778`, `:816`, `:1014`.)

**The re-assert does not take effect.** Workerman runs `onWorkerStart` inside a
Swoole coroutine, and from there `Coroutine::set(['hook_flags' => …])` updates the
reported option but cannot un-swap handlers that are already installed. Isolated
A/B, 2 repeats, alternating order, both starting from hooks physically installed
as `SWOOLE_HOOK_ALL`:

```text
re-assert OUTSIDE any coroutine   REPORTED=0x42fe  curl=3003.7ms TICKS= 0  -> cURL unhooked (intended)
re-assert INSIDE a coroutine      REPORTED=0x42fe  curl=3006.2ms TICKS=29  -> cURL still HOOKED
```

⚠️ **Both report `0x42fe`.** Reading `Swoole\Coroutine::getOptions()['hook_flags']`
after the re-assert therefore **cannot** tell you whether it worked — the obvious
check is the one that lies. The only reliable probe is behavioral: run a blocking
call and see whether a sibling coroutine keeps ticking.

Consequence: the SIGSEGV mitigation the allowlist exists for — keeping the
FILE(io_uring) / PROC / CURL / blocking-function hooks off the PHP 8.5 /
Swoole 6.2.1 / kernel-7 io_uring stack — **is not in force in any worker.** That
needs its own step.

Confirmed in a production-shaped harness that reproduces `start.php`'s master
setup *and* the per-worker re-assert verbatim, 3 repeats each, alternating:

```text
MODE=prod     hook_flags BEFORE re-assert=0x7fbff7ff AFTER=0x42fe  (reported)
MODE=prod     onWorkerStart-coroutine  https  elapsed=10006.1ms SIBLING-TICKS=99
MODE=prod     child-coroutine          https  elapsed=10005.7ms SIBLING-TICKS=99
MODE=prod     child-coroutine CONTROL  http   elapsed= 3012.0ms SIBLING-TICKS=30  HTTP 200
```

### Which cURL option is the bound

`CURLOPT_TIMEOUT` is. `CURLOPT_CONNECTTIMEOUT` is a narrower duplicate: in
libcurl the connection phase includes the TLS handshake, so an `https://`
request to a silent peer is ended by `CURLOPT_CONNECTTIMEOUT` regardless.

This matters because it makes the obvious test vacuous. Deleting the
`curl_setopt($ch, CURLOPT_TIMEOUT, ...)` line and re-running an https-only
version of the guard left it **fully green** — the connect timeout was doing the
work. The same mutation against a plain `http://` peer (connection phase
completes, then cURL waits for a response body that never comes) hung past 60 s.
The guard therefore uses http for the load-bearing case. If you add a case here,
make sure it can still distinguish those two options.

Regression guards: `tests/Unit/Common/Http/EventLoopTlsTest.php` (routing
predicate) and `tests/Unit/Plugins/OAuth2/OAuth2HttpClientTimeoutTest.php`
(the cURL bound actually firing). The latter signals a lost bound by hanging,
not by failing.

### Correction (2026-11-10) — "that needs its own step" has since shipped

The sections above narrate the pre-fix world and stay verbatim as the record.
What changed:

- **The curated mask now reaches every worker.** `start.php` replaced the
  in-coroutine `Coroutine::set()` re-assert with `HookDelivery::enforceAndVerify()`
  (`src/Server/Runtime/HookDelivery.php`), called by `$applyCuratedCoroutineHooks()`
  at the top of every `onWorkerStart` (closure at `start.php:244-252`, seven arms
  at `:304`, `:727`, `:962`, `:1027`, `:1094`, `:1297`, `:1614`). The delivery does
  **not** trust the option read that this section proved lies: it installs via
  `Swoole\Runtime::enableCoroutine($flags)` (the full-mask *replacement* API, callable
  from inside a coroutine) and then runs a **behavioral probe** — a sibling
  coroutine ticking ~every 2 ms around a deliberately-stalling cURL call; a hooked
  cURL yields (dozens of ticks), an unhooked one does not. Failure throws
  `HookDeliveryException`, and every worker's start guard re-raises it loudly so
  the child dies at boot instead of running the crash-prone full mask — the
  background-timers fork's comment states the doctrine: "an undelivered hook
  allowlist is NOT best-effort" (`start.php:1038-1043`).
- **Consequence for this entry:** the yield the "Why the cost is stated as a
  stall when it currently is not one" section measured away is gone. The
  prediction made there materialized — this fetch **is** now the ≤10 s
  single-worker stall the Cost row states, and the `CURLOPT_TIMEOUT` bound is the
  live mitigation, not a paper one. Nothing else in this entry needs a rewrite:
  the bound, the guards, and the "which cURL option is the bound" note all
  describe the shipped shape.

### 2026-12-03 data-plane re-cost — the whole-library metadata match sweep (S-server-metadata-08, finding phlix-server-metadata-004)

The Site row above lists `MetadataHttpClient` among the fallback holders, and
the Cost row justified the door as a **control-plane** trade. That framing was
incomplete: the whole-library match sweep is bulk **data-plane** use of the same
door. `LibraryMetadataMatcher::matchBatchConcurrently()` runs admin-triggered on
the 14 HTTP workers (LibraryController / MediaMatchController), and with the
canonical provider bases https-only (TMDB `api.themoviedb.org`, TVDB
`api.thetvdb.com`), **every** fetch in the sweep takes the blocking arm on a
Swoole-shaped loop. A 50-item batch is therefore up to 50 serialized stalls
(each ≤10 s per fetch, ≤30 s per item with the S-server-metadata-01 retry-wall
budget above) — the fan-out's advertised 8-way overlap was zero on this shape.

Disposition (option (c) of the finding's menu; option (b) stays blocked on
S-server-metadata-02, which has not landed): `LibraryMetadataMatcher` now
derives its fan-out width from this entry's own predicate via
`effectiveFanOutWidth()` — serialized (1) on a loop that routes https to the
blocking cURL arm, the 8-wide SV-3.5 ceiling only on async-live loop shapes.
The register's cost for the sweep is accordingly the honest serialized sum, not
an overlapped one. `tests/Unit/Common/Http/EventLoopTlsTest.php` and
`tests/Unit/Media/Metadata/LibraryMetadataMatcherFanOutWidthTest.php` pin the
loop-shape × provider-host matrix and the width decision. **If
S-server-metadata-02 ever exempts the metadata hosts on the async path, the
sweep regains real overlap and this row re-opens for re-cost.**

### 2026-12-03 data-plane amplification, cured off the workers — domain-event webhook delivery (S-server-plugins-16, finding phlix-server-plugins-019)

The Site row lists `WebhookHttpClient` among the fallback holders and the Cost
row reads "on a control-plane call". For the domain-event path that framing was
a fiction: `WebhookService::emit()` — reached from `WebhookEventSubscriber` for
every `playback.*`, `library.updated` and `user.*` event **on the serving
workers** — armed one zero-delay `Timer` per matching subscription, and because
Timer callbacks are never coroutines each fired callback took the blocking cURL
arm inline on that worker's next tick. A slow https receiver therefore cost
**per event × per subscription** (≤5 s connect + ≤10 s read each, serialized),
and the in-process retry timers re-armed the same stall on whatever seat ran
the attempt. This is the same door Exception 2 registers; the blast radius was
the data plane.

Disposition (the finding's "dedicated count=1 drain leg"): `emit()` is now
**persistence-only** — one event INSERT plus ONE multi-VALUES delivery INSERT,
zero timers; rows are due-at-birth (migration 133), so the count=1
`webhook-retry-sweep` worker (30 s poll, 10 s boot catch-up) executes every
first attempt through `sweepDueDeliveries()`, and `handleFailedDelivery()`'s
one-shot retry arm now lands only on the seat that just performed the POST.
Tradeoff, disclosed: first-attempt freshness moves from "next tick" to "next
poll" (≤~30 s steady-state) in exchange for zero serving-worker stalls; the
claim-before-post law (S-server-plugins-10) makes the extra pickup latency
safe, and the synchronous `dispatchToSubscription()` legacy surface stays a
deliberate admin-path call, not a domain-event path. On the drain seat's
main-stack tick, https still serializes on the verified blocking cURL arm per
this exception — worst cost is `SWEEP_BATCH_SIZE` (50) rows × ≤15 s per tick,
webhook freshness only, paid by one worker that serves nothing. Wherever a
delivery is driven from inside a coroutine the async arm becomes the live path
where legal (http:// on any loop; https off the Swoole loop) — no nested loop
is ever started from a tick (the serialized-honestly doctrine above).
Regression guards: `WebhookServiceTest::testEmitWritesOneBatchedDeliveryInsertAndZeroDeliveryReselects`
(zero-timer leg), `::testEmitPersistsWithoutTouchingHttpClient`,
`::testSweepInsideCoroutineTakesAsyncArm`,
`::testSweepOnMainStackNeverTouchesAsyncArm`, and the rotated
`::testThrowingDependencyInsideATimerCallbackIsContainedAndLogged`.

---

## Exception 3 — SyncPlay write-through bridge publish (unix socket, S445)

| | |
|---|---|
| Site | `src/Session/SyncPlay/SyncPlayBridgePublisher.php::send()` — `stream_socket_client('unix://…')` + **one single** `fwrite()` |
| Reached from | the three `SyncPlayController` mutation rails (create / join / leave), only *after* the durable snapshot write, on an HTTP worker |
| Why it exists | S445 write-through publish: the REST side owns persistence and hands the mutated group to the single WS worker over a private unix socket (`docs/dev/SYNCPLAY_WRITE_THROUGH_BRIDGE.md`). The WS worker receives only — it never runs this write. |
| Bound | connect timeout `syncplay_bridge.publish_timeout_ms / 1000` (default **0.25 s**), and the write itself is structurally bounded: the frame is capped at `SyncPlayBridge::MAX_PUBLISH_FRAME_BYTES` (160 KiB) and sent in **one** `fwrite` — never chunked, never retried. |
| Cost | ≤0.25 s of one HTTP worker in the pathological case; measured 0.1 ms in the normal case, missing listener, oversized frame, and against a wedged never-draining listener. |

### Why a *single capped* write, not a write-until-done loop

Measured on this venue under `SWOOLE_HOOK_UNIX` (the curated allowlist includes
UNIX/UDG): on a fresh connection to a listener that accepts and then never
drains, one non-blocking `fwrite` absorbed **219 264 bytes** into kernel
buffers — and the *second* chunked `fwrite` blocked **forever**, despite
`stream_set_blocking(false)` and a `select()` reporting the stream writable.
A partial-write retry loop is therefore *unbounded* here, which is exactly what
this register forbids. Capping the frame below the measured single-write
absorption floor and writing it exactly once converts "retry until done" into
"done or refused, instantly": oversize is rejected before any syscall.

```text
normal frame → wedged listener : result=true  elapsed=0.1ms
219264B chunk 1 (of 400KB)     : absorbed whole, then chunk 2 blocked forever  ← why no chunking
oversized frame (200KB name)    : result=false elapsed=0.1ms  (refused, never sent)
no listener (missing file)      : result=false elapsed=0.1ms
```

A 160 KiB cap is ≈3.3× the measured worst legitimate frame (a `MAX_MEMBERS`-full
group serialize = 48 422 bytes), so legitimate publishes always fit under the
bound; a group whose frame would not fit is a defect surfaced by a warning, not
a silent stall. Loss posture (fire-and-forget, self-healing) is stated in the
bridge model doc; failure of this write **never** fails the REST response.

Regression guards: `tests/Unit/Session/SyncPlay/SyncPlayBridgeTest.php`
(including the wedged-listener anti-hang pair).

---

## Exception 4 — SSDP device-description fetch (H1, `stream_context` + `fopen`)

| | |
|---|---|
| Site | `src/Discovery/Ssdp/SsdpDiscovery.php::fetchOnceBounded()` — one `fopen()` + one capped `stream_get_contents()` per hop |
| Reached from | `GET /api/v1/dlna/renderers` (`RendererListController::listRenderers()` → `PlayToManager::discoverRenderers()` → `RendererDiscovery::getRendererDescription()`), synchronously per discovered device, on an HTTP worker |
| Why it is sync | Renderer discovery is an operator-triggered, authenticated, low-frequency listing of LAN devices; the fetch target is a LAN peer whose description is a few KB. Making it async would require threading a promise through the whole DLNA discovery family for a call that real devices answer in milliseconds. |
| Bound | stream `timeout = 5 s` (`FETCH_TIMEOUT_SECONDS`), `follow_location = 0` + a manual hop budget of 3 (`MAX_REDIRECT_HOPS`), and a hard read ceiling of 1 MiB (`MAX_RESPONSE_BYTES` — the read stops at cap + 1 so oversize is refused, not buffered). Additionally the target is gated BEFORE the socket to RFC1918-only addresses, so the peer is on the LAN segment, not an internet host under attacker pace. |
| Cost | Worst case 4 × 5 s of one HTTP worker against a hostile/throttling LAN peer that trickles under the byte cap; sub-second against real devices; zero against refused URLs (the gate refuses before any syscall). |

The `timeout` stream option bounds the connect **and** the gap between reads, not
the whole transfer — a drip attacker that sends one byte every 4 s within the
1 MiB ceiling is the pathological bound above. That is the accepted cost of
keeping the sync fetch; it is deliberately not unbounded like the pre-H1 code,
which followed redirects inside the wrapper with no hop budget and no size cap.

Regression guard: `tests/Unit/Discovery/Ssdp/SsdpDiscoverySsrfTest.php`.

---

## Exception 5 — IGD / NAT-PMP / STUN port-forward chain (H1(d)/H3/M4, raw sockets)

| | |
|---|---|
| Site | `src/Network/UpnpIgdClient.php` — `discoverGateway()` (UDP M-SEARCH + `socket_select` loop), `asyncHttpGet()` (Swoole client or blocking `fsockopen`), `soapRequest()` (`stream_socket_client`, plain or TLS); plus the `NatPmpClient` / `StunClient` legs the same call chain drives |
| Reached from | `POST /api/v1/admin/remote/portforward/{enable,disable}` and `GET …/status` (`AdminHubController::portForward*()`), synchronously via `PortForwardService::autoConfigure()` / `disable()` → `discoverGateway()` → `getExternalIp()` / `addPortMapping()` / `removePortMapping()`, on an HTTP worker |
| Why it is sync | One-shot, admin-triggered control-plane operation against the LAN router; converting the whole `Phlix\Network` socket family to promises would touch every leg (SSDP, SOAP, NAT-PMP, STUN) to accelerate a call no viewer request ever makes. |
| Bound | Bounded on every leg — the long pre-fix paragraph form of this cell outgrew the table; the same content, unedited, now reads itemized under **"The bound, itemized"** below the table (prose-currency pass 2026-11-10). |
| Cost | Zero against refused or spoofed targets (refused pre-socket); against a silent LAN router worst case ≈ the discovery budget (3 s) plus a bounded 5 s per follow-up — one of the 14 HTTP workers, only while an operator clicks port-forward. |

### The bound, itemized

(The table cell this list replaces was the same prose at the same tip, unwrapped
by the 2026-11-10 prose-currency pass; content unchanged.)

- **Discovery loop.** `discoverGateway()` is hard-bounded to `$timeout`
  (default 3000 ms) measured in **one** monotonic unit (`hrtime(true)` ms, H3 —
  the pre-fix code double-scaled elapsed-ms and fed `socket_select()` a negative
  timeout, busy-spinning one worker at 100% CPU for the whole window) with
  `socket_select` slices ≤ 500 ms, matching `NatPmpClient`.
- **Socket options.** `SO_RCVTIMEO`/`SO_SNDTIMEO` 3 s; every HTTP/SOAP socket
  5 s connect.
- **Pre-socket target gate (H1(d)).** The SSDP `LOCATION` must be an http(s)
  **literal IP equal to the datagram source** and every downstream fetch/SOAP
  target must be LAN-routable, enforced **before any socket** via
  `LanEndpointGuard`; `<controlURL>`s are same-host-pinned (`resolveUrl()`
  returns null for foreign absolutes).
- **TLS posture (M4).** The https SOAP branch verifies peer cert, name and SNI
  (self-signed IGD TLS is refused — the service falls back to NAT-PMP).
- **Reply source-pinning (L4).** NAT-PMP/STUN replies from a source other than
  the configured gateway/STUN host are discarded.
- **Bounded reads.** Reply reads in `asyncHttpGet()` (both arms) and
  `soapRequest()` go through `readResponseBounded()`: the same 1 MiB ceiling as
  the fetch paths (`LanEndpointGuard::MAX_RESPONSE_BYTES`) and a 5 s ceiling on
  the gap between chunks (`RESPONSE_IDLE_TIMEOUT_SECONDS`, mirroring
  `FETCH_TIMEOUT_SECONDS`); oversize or stalled reads fail loud (null).
- **Drip-attacker honesty.** As in Exception 4, the caps bound bytes and
  per-gap silence, not wall clock — a drip attacker that keeps a chunk arriving
  inside every 5 s gap under the 1 MiB ceiling is the pathological bound, never
  an unbounded read.

Regression guards: `tests/Unit/Network/UpnpIgdClientTest.php` (LOCATION source-pin
and cross-host `controlURL` refusals via reflection; bounded-read oversize abort,
short-reply passthrough and stalled-stream timeout via reflection on
`readResponseBounded()`),
`tests/Unit/Network/NatPmpClientTest.php` (wrong-source discard then correct-source
accept, forked-responder wire tests),
`tests/Unit/Network/StunClientTest.php` (wrong-source reject, correct-source accept,
forked-responder wire tests),
`tests/Unit/Common/Net/LanEndpointGuardTest.php`.

---

## Exception 6 — DLNA / HDHomeRun description fetch and renderer SOAP control (H1(a)-(c))

| | |
|---|---|
| Site | `src/Dlna/DeviceRegistry.php::fetchBounded()` (UDP-discovered `LOCATION` → `fopen` GET), `src/Dlna/RendererControlClient.php::sendSoapRequest()` (SOAP POST to the pinned control URL), `src/LiveTv/Tuners/HdHomeRun/HdHomeRunDiscovery.php::fetchBounded()` and `HdHomeRunApiClient::get()` (lineup fetch), `HdHomeRunDiscovery::sendSearch()` (`HdHomeRunDiscovery.php:137-189` — the SSDP UDP M-SEARCH broadcast and its receive loop) |
| Reached from | SSDP device registration (discovery loops), DLNA renderer listing/playback, and the LiveTv HDHomeRun tuner scan — `GET /api/v1/admin/livetv/tuners/scan` (`Application.php:1679`, AdminMiddleware group → `AdminLiveTvController::scanTuners()` → `LiveTvManager::discoverTuners()` → `HdHomeRunTunerDriver::discoverDevices()` → `HdHomeRunDiscovery::discover()` → `sendSearch()`) is the SSDP receive loop's only caller; the controller docblock says POST, the route is registered GET (same stale-verb note Exception 20 records). All admin/device-triggered paths on HTTP workers, not the media-serving hot path |
| Why it is sync | LAN-peer description documents and SOAP frames are kilobyte-sized single request/response exchanges served by the same-segment device; same rationale the register already accepts for Exception 4. |
| Bound | Every `LOCATION` is **source-pinned**: the host must be a literal IP equal to the datagram source (`literalIpEqualsSource`) and not a refused address (loopback / `0.0.0.0` / link-local incl. `169.254.169.254` / CGNAT / multicast), enforced **before any socket**. Device descriptions and lineup JSON are fetched with `follow_location = 0` (`max_redirects = 1`) — no automatic redirect walking — with a 3–5 s stream timeout and a hard 1 MiB read ceiling (`LanEndpointGuard::MAX_RESPONSE_BYTES`, read stops at cap+1). `presentationURL`/`<controlURL>`/`<URLBase>` values are same-host-constrained (`sameHostAbsolute`); foreign absolutes are dropped at parse. SOAP replies are capped the same way; renderer URLs failing the LAN gate are rejected in the `RendererControlClient` constructor (fail-loud). `LIBXML_NONET` closes XXE-external-fetch on every `simplexml_load_string` in the touched family. **SSDP receive loop:** `SO_RCVTIMEO`/`SO_SNDTIMEO` are set to `timeoutSecs` — `config/livetv.php` `hdhomerun.ssdp_timeout_secs` (shipped default **5 s**, ctor default 5 at `HdHomeRunDiscovery.php:56`, coerced in `LiveTvServicesProvider`) — and the `while (true)` `socket_recvfrom` loop breaks when the call returns false with EAGAIN (the timeout arm) or 0, so the collect phase is one timeout window plus a datagram drain (each already-queued reply reads without a fresh wait). The bound's FIRING is measured below. |
| Cost | Zero against spoofed/off-segment targets (pre-socket refusal); worst case per accepted fetch is the per-site timeout (3–5 s, 10 s for the shipped SOAP control timeout) of one HTTP worker against a silent LAN device; a per-device loop, not a per-viewer-request path. The SSDP receive loop adds one bounded collect window: **≤ the configured `ssdp_timeout_secs` (5 s by default)** of one HTTP worker per admin tuner scan, before the per-device description fetches this row already costs. |

Regression guards: `tests/Unit/Dlna/DeviceRegistrySsrfTest.php`,
`tests/Unit/LiveTv/Tuners/HdHomeRun/HdHomeRunDiscoverySsrfTest.php`,
`tests/Unit/Dlna/RendererControlClientLanGateTest.php` (constructor LAN-gate throws,
executed pre-socket — the legacy `RendererControlClientTest.php` is `@group network`
and needs a live renderer, so it guards nothing in the default suite),
`tests/Unit/Common/Net/LanEndpointGuardTest.php`.

### The SSDP receive loop registered (2026-12-28, S-stream-037, finding phlix-server-stream-040)

Until this note the entry covered only the `fopen`-based fetch legs. The SSDP
receive loop — `HdHomeRunDiscovery::sendSearch()`
(`src/LiveTv/Tuners/HdHomeRun/HdHomeRunDiscovery.php:137-189`) — is a raw
ext-socket loop (`socket_create` → `socket_sendto` → `while (true)
socket_recvfrom`) and was not named anywhere in the register: the ~5 s discovery
stall on the admin tuner scan was undocumented. It is bounded — the loop breaks
on the `SO_RCVTIMEO` EAGAIN arm — and the bound now has a birth certificate.

Measurement (2026-12-28, dev host `myadmin1.interserver.net`, PHP 8.3.38 CLI,
plain — no swoole loop in play, so this is the bound firing, not coroutine
scheduling). A verbatim copy of `sendSearch()`'s socket choreography dialled a
loopback UDP port with no listener; this venue returns no ICMP for closed UDP
ports, so the peer is silent by construction:

```text
SO_RCVTIMEO=1s  elapsed=1,010.9ms  break=EAGAIN-TIMEOUT
SO_RCVTIMEO=2s  elapsed=2,047.9ms  break=EAGAIN-TIMEOUT
SO_RCVTIMEO=5s  elapsed=5,119.9ms  break=EAGAIN-TIMEOUT  (shipped default; second repeat 5,310.9ms)
no SO_RCVTIMEO  still inside the FIRST socket_recvfrom() when the harness was
                killed at its 120 s wall ceiling — the in-loop deadline check
                never got a turn, because the call does not return
```

The scaling rows are the conviction: the wait tracks the option, bound plus
select granularity. The no-option control shows what the absence of
`SO_RCVTIMEO` costs — an indefinite freeze with no way out from PHP, which is
exactly the shape this register forbids. The external TEST-NET control send was
refused by this venue's egress policy (`errno 1`, before any receive), so the
loopback silent-peer rows stand as the measurement.

Venue note: the curated hook mask includes `SWOOLE_HOOK_SOCKETS`
(`src/Server/Runtime/SwooleRuntime.php` `SAFE_HOOK_NAMES`), so inside a
coroutine the recv yields; the scan handler is not itself a coroutine, so on the
request stack the ≤ 5 s window is a real freeze of that worker — same
coroutine-or-freeze duality Exception 2 records, and the Cost row states the
stall.

Regression guards: the existing family guards stand (`HdHomeRunDiscoverySsrfTest`
pins the LOCATION source-pinning and bounded description fetch;
`HdHomeRunDiscoveryTest::testDiscoverReturnsEmptyOnNetworkError` covers the
error arm). **No test shows the `SO_RCVTIMEO` bound firing** — the measurement
above is that evidence. Retake it whenever `sendSearch()`'s socket
choreography or the `ssdp_timeout_secs` default changes.

---

## Exception 7 — admin-inline arbitrary-path music scan (`POST /api/v1/music/scan`)

| | |
|---|---|
| Site | `src/Server/WebPortal/WebPortalRouter.php::scanMusicDirectory()` → `MusicLibraryService::scanDirectory()` → `MusicLibraryScanner::scanDirectory()` — synchronous recursive tree walk + per-new-file tag/ffprobe work, inline on the request. |
| Reached from | `POST /api/v1/music/scan`, registered ONLY inside WebPortalRouter's `AdminMiddleware` group (M-1, security scan @9e765895). Before M-1 this sat behind bare `AuthMiddleware`, so ANY authenticated user could stall a worker on an arbitrary absolute path; the gate now rejects unauthenticated (401) and non-admin (403, audited) callers before the handler runs — a denied caller performs zero disk I/O (`tests/Unit/Server/WebPortal/MusicScanAdminGateTest.php`). |
| Why it is sync | The endpoint takes a raw operator path with no library context. The queue mechanisms that exist are shape-incompatible: `library_scan_jobs` requires `library_id NOT NULL` (FK) and `MaintenanceTask::MODE_QUEUED` covers only `storage-snapshot` and `dedupe-paths` (`MusicLibraryScanner` itself documents that this legacy path runs "WITHOUT a sink — there is no job row"). Building an arbitrary-path scan queue is NEW infrastructure, explicitly out of scope for M-1; the admin gate is the containment shipped instead. |
| Bound | **HONEST STATEMENT: there is no enforced timeout on this call.** Unlike Exceptions 1/4, the walk length is unbounded by construction (bounded only by the tree the admin names). What IS bounded: WHO may invoke it (admin role check, `users.is_admin`, pre-handler), HOW OFTEN (an operator action, not a viewer path — no client calls it on playback), and the failure evidence (non-admin attempts reach the audit log via `AdminMiddleware::checkAccess()`). The duration scale is measured upstream: `LibraryController::rescan()`'s S145 note records 9 h 55 m for the 61,111-track production rescan; this endpoint's incremental mode is the "minutes" side of that S145 comparison (post-S151 wall clock is UNMEASURED for the incremental path — stated, not assumed). |
| Cost | One of the 14 HTTP workers (`start.php`, `$httpListen['workerCount']`) is frozen for the whole scan — ~1/14 of HTTP capacity — for as long as an admin scans a tree. No WS/heartbeat/timer/relay worker is involved. Concurrent scans multiply the stall across workers, one per request. |

If a future step moves this route behind a queue (the honest long-term fix,
per this file's own rule that a timerless exception "is an unbounded stall with
a comment next to it"), this entry retires with it. Until then the entry exists
so the stall is REGISTERED rather than discovered: the M-1 scan finding was
about exposure to every user; the residual exposure is admin-triggered only.

Regression guards: `tests/Unit/Server/WebPortal/MusicScanAdminGateTest.php`
(gate + zero-disk-I/O-on-refusal), `tests/Unit/Server/WebPortal/WebPortalRouterWirePathGuardTest.php`
(route lives in the admin-conditional group and vanishes unwired).

---

## Exception 8 — resident NAT-PMP maintenance (`phlix-natpmp-maintenance` worker)

| | |
|---|---|
| Site | `src/Network/NatPmpMaintenanceWorker.php` — the persistent 60 s tick and the one-shot 15 s boot-catchup `Workerman\Timer` call `PortForwardService::renewOnce()` inline; the §3.2.1 announcement path `handleAnnouncement()` calls `PortForwardService::autoConfigure()` inline when a source-pinned announcement changes the announced external IP or regresses the gateway uptime stamp. The UDP receive side itself (Workerman `onMessage` on `udp://0.0.0.0:5350`, multicast-joined to `224.0.0.1`) is event-loop-native and never blocks. |
| Reached from | The dedicated `count = 1` worker `phlix-natpmp-maintenance` (`start.php`, §4f-bis — spawned only when `config/port-forward.php` still asks for port forwarding; effective admin overrides are re-read inside the worker via the container). Renewal runs ONLY when due: the persisted `mapping_renew_at` deadline (half the GRANTED lease, DHCP-style, RFC 6886 §3.3) gates every tick through the pure `NatPmpMaintenance::plan()`, and `disable()` nulls the deadline so the tick stops without resurrecting a deleted mapping. Reconfigure runs ONLY on a genuine announcement change and is commit-before-act deduped: the first packet adopts the new baseline synchronously, every retransmit of the same announcement settles to `observed-unchanged` with zero I/O. |
| Why it is sync | The `Phlix\Network` client family is already the registered sync set of Exception 5; maintenance moves those same bounded exchanges OFF the 14 HTTP workers onto a worker whose only job is this subsystem — the daemon previously had NO resident owner for lease renewal (requests were admin-click-only), so the alternative to this entry was mappings silently aging out, not a non-blocking implementation. Duplicating four socket clients as promise-based variants to serve a once-per-half-lease tick is exactly the "accelerate a call no viewer request ever makes" cost Exception 5 declined. |
| Bound | Every leg inherits its Exception 5 bound: NAT-PMP exchanges hard-stop at the ctor `$timeout` (default **3000 ms**) tracked in monotonic `hrtime` with `socket_select` slices ≤ 500 ms, replies source-pinned to the gateway; STUN binding select 3 s; IGD M-SEARCH 3 s with `LanEndpointGuard` pre-socket refusals and 1 MiB / 5 s-idle bounded follow-ups. Failures park `mapping_retry_at` on an exponential backoff — base 60 s, doubling per consecutive failure, capped at **900 s** (`NatPmpMaintenance::nextRetryDelay`) — so a persistently silent gateway costs at most ONE bounded chain per backoff slot instead of hot-looping every 60 s. Announcements arriving during a renewal stall queue in the kernel socket buffer and are processed next loop turn; a bind failure at boot degrades to renewal-only mode with one loud log line and never crashes the worker. |
| Cost | Measured 2026-10-01 on the dev host against a silent-but-reachable peer (loopback, no responder): `discoverGateway` **3004 ms** + `addPortMapping` **3005 ms** → renewal chain ≈ **6.1 s** worst case, at most once per half-lease deadline (default 7200 s lease → every ~1 h, or every 15 min at the smallest honest half-lease), plus a single boot-catchup attempt. An ICMP-refused / unroutable gateway short-circuits `sendto` in ≈ 1 ms (measured). The announcement-triggered full cascade is IGD 3 s + NAT-PMP 6 s + STUN 3 s ≈ **12 s** worst case with every leg silent — and only ever on a real gateway IP change, which is by nature rare (reboot / re-assign). Blast radius: the dedicated worker only; zero HTTP/WS/heartbeat capacity is touched. Non-due ticks are pure state reads (µs). |

Regression guards: `tests/Unit/Network/NatPmpMaintenanceTest.php` (plan
precedence, announcement parser, change detection, backoff curve),
`tests/Unit/Network/NatPmpMaintenanceWorkerTest.php` (timer set exactly
{15 one-shot, 60 persistent}, double-arm idempotence, tick matrix against real
state files, source filter, commit-first dedup, bind-failure degrade),
`tests/Unit/Network/NatPmpAnnouncementWireTest.php` (loopback wire test incl. a
real `224.0.0.1` multicast join → production listener receive, gated on a
pre-built raw-socket round-trip probe).

---

## Exception 9 — the background-timers fork (registered 2026-11-10, prose-currency pass)

| | |
|---|---|
| Site | `start.php:1013-1052` — the `count = 1` worker named `phlix-background-timers`; its body is `Application::startBackgroundTimers()` (`src/Server/Core/Application.php:3070`), which arms, in order: the newsletter sweep (`registerNewsletterTimer` `:2953` — a 60 s due-gated, per-sweep-capped campaign sweep whose send legs do SMTP/file IO; the older unbounded `while (getPendingCount() > 0)` drain that first motivated this entry was itself fixed before this line was written, so the current shape is what is registered here), scheduled backups (`startBackupTimerIfEnabled` `:3277` — archive work inline in the callback), the storage-snapshot timer (`startStorageSnapshotTimer` `:3403`, which "shells out to `du -sb` per vault bucket" per `:3168`), the transcode stale-job reaper (`:3439`, default check every 45 s), the core update check (`:3231`, which arms the `CoreUpdateCheckWorker` fetch legs), the maintenance-queue drain (`startMaintenanceQueueTimer` `:3183` → `src/Admin/Maintenance/MaintenanceQueueWorker.php`: `POLL_SECONDS = 5` (`:52`), `Timer::add` (`:93`), `drain()` (`:107`) — and the queue's own docblock (`:33`) names the blocking profile: `du -sb` children and whole-`media_items` scans, which is exactly why the HTTP side only ENQUEUES (`Application.php:3097`)), and the hourly stats-retention sweep (`:3134`, batched DELETEs, `STATS_RETENTION_SWEEP_INTERVAL = 3600`). |
| Reached from | No request path. Timers fire on the fork's own schedule; the fork is spawned unconditionally next to the HTTP/WS workers (`start.php:1013`). |
| Why it is sync | These tasks are subprocess-bound (`du -sb`, archive writers) or whole-table by nature (`media_items` walks). The design answer is not an async rewrite — it is **containment**: they already run on a dedicated `count = 1` process whose only job is this subsystem. |
| Bound | Subprocess legs are bounded by their own work and the single-runner property (`count = 1` makes "one maintenance job at a time" true); the queue drain is poll-bounded (5 s cadence, one drain per tick) and boot-reaps exhausted-attempt rows so a wedged job cannot spin the queue; the newsletter leg is due-gated with a per-sweep send cap and a 60 s sweep period; the reaper/sweep legs are short batched DB work whose MySQL legs ride the hooked TCP path. The residual unbounded shape is honestly stated where it exists: a maintenance job that runs long (a whole-vault `du -sb` on a big library) delays every other timer on this fork for its duration — including the next `du -sb`. |
| Cost | **Bounded blast radius by construction: the fork is not on any latency-critical path.** Nothing shares it — no HTTP worker, no WS/SyncPlay worker, no heartbeat or relay tunnel process. A stall here costs freshness of backups / storage stats / queue latency / newsletter sends, never playback or API availability. That containment is the exception's whole justification, and it is why the fork's start body re-raises `HookDeliveryException` loudly (`start.php:1038-1043`) while treating *everything else* as best-effort: the timers degrade silently by design, but running them under the crash-prone full hook mask is not a degradation the fork may accept. |

### Currency note (2026-12-02, S-server-platform-03)

The admin HTTP surface for backup create/restore (`BackupController::create()`/`::restore()`) gains a MODE_QUEUED door: with its `MaintenanceJobRepository` seam wired, it enqueues the reserved pair `backup-create`/`backup-restore` and answers immediately instead of running a multi-minute dump/tar/extract on one of the 14 HTTP workers. The drain seat for that pair is `BackupMaintenanceTask`, which lands on *this* fork's containment surface (one job per tick, `count = 1` serialises it against everything else here); arming its timer and binding the controller seam are server-core wiring rows. Until both land, nothing in the table above changes: the door is dormant and backup/restore cost its seat whatever seat currently calls it. The register's Scope note for this exception's wording (which group owns which line) is unchanged; the table rows above remain the literal current inventory.

---

## Exception 10 — OMDb plugin https lookups routed to blocking cURL (registered 2026-11-12, OMB-6)

| | |
|---|---|
| Site | The vendored plugin `detain/phlix-plugin-omdb`, `src/OmdbApi.php` (not in this tree): `httpGetJson()` reroutes a cache miss to `httpGetJsonCurl()` → `performCurlRequest()` (one `curl_exec()`) whenever `requiresBlockingCurl()` is true — an `https://` URL **and** `Worker::$eventLoopClass === 'Workerman\Events\Swoole'`. That predicate is a string-compare mirror of `Phlix\Common\Http\EventLoopTls::requiresBlockingCurl()`; the plugin cannot import a server class, so it restates the comparison. Every OMDb URL is https, so under the production adapter **every** OMDb cache miss takes this arm. |
| Reached from | The `library-scan` managed worker only: `BackgroundEnrichmentSubscriber::drainTick()` (a re-arming 1 s `Workerman\Timer`, wired in the library-scan fork at `start.php:1375`) → `PluginMetadataEnricher` → `PluginSourceConsultation::consult()` → `OmdbPlugin::search()` (`OmdbApi::search()`) and then, only on a hit, `OmdbPlugin::getDetails()` (`OmdbApi::getByImdbId()`). Dispatch is due-gated by `SourceRateLimiter` at `config/metadata.php` `background_enrichment.source_intervals.omdb = 90` (s). The HTTP workers bootstrap enabled plugins too (`start.php:370`), so the source is *registered* there, but no HTTP-side path consults it: the resolvers' `includePluginSources` opt-in has no production caller. If one is ever added, this entry's Cost row is void and must be re-costed against the 14 HTTP workers before it ships. |
| Why it is sync | Exception 2's reason, inherited: under `Workerman\Events\Swoole` the plugin's async `workerman/http-client` arm stalls after the TLS handshake and never completes, so the async arm is structurally dead in production. A bounded blocking fetch on a quota-capped, 90 s-paced enrichment call beats a request that can never complete. |
| Bound | `CURLOPT_TIMEOUT => HTTP_TIMEOUT_SEC` (**10 s**). `CURLOPT_CONNECTTIMEOUT` is set to the same 10 s and is the narrower duplicate described under Exception 2. `CURLOPT_PROTOCOLS`/`CURLOPT_REDIR_PROTOCOLS = CURLPROTO_HTTPS` and `CURLOPT_FOLLOWLOCATION = false` keep the key-bearing request on one https hop. The bound was measured firing (below). |
| Cost | **≤ 10 s of the `library-scan` worker per request**, ≈ 20 s worst case per enriched item (a `search()` that answers just inside its bound, then a `getDetails()` that stalls; a stalled `search()` returns no hit, so `getDetails()` never dispatches and the item costs 10 s). OMDb is consulted at most once per 90 s. The plugin's own 0.25 s inter-request spacing (`RATE_LIMIT_INTERVAL_SEC`) goes through `Timer::sleep()`, which is cooperative on this repo's Workerman 5. While the key's daily-limit cooldown is armed, cache misses short-circuit with zero I/O. Blast radius: the `library-scan` worker (`config/process.php`, `count = 1`, curated hook mask applied at `start.php:1316`, so cURL is unhooked and the stall is real). Scan-job progress, `MediaItemAdded` dispatch and the smart-collection refresh on that worker pause for the stall. Zero HTTP, WS, heartbeat, timer-fork or relay capacity is touched. |

### Measurement (2026-11-12, birth certificate)

Taken on the dev host with PHP 8.3.6 CLI and libcurl 8.5.0, against the plugin at
`baf389fe`. The probe called the real `OmdbApi::performCurlRequest()` by reflection,
with TLS verification off so a self-signed loopback peer was reachable. Two
silent-peer shapes were tested, twice each:

```text
A  TLS peer, handshake completes then silent (openssl s_server, request received)
   elapsed=10003.1ms  "Operation timed out after 10002 milliseconds with 0 bytes received"
   elapsed=10002.8ms  "Operation timed out after 10002 milliseconds with 0 bytes received"
B  TCP peer that never accepts / never handshakes
   elapsed=10002.7ms  "Connection timed out after 10002 milliseconds"
   elapsed=10002.5ms  "Connection timed out after 10002 milliseconds"
```

Shape A is the load-bearing case. With the same option set **minus**
`CURLOPT_TIMEOUT`, the shape-A request was still hanging when it was killed at
30 s (exit 124). The same mutant against shape B ended at 10 003 ms, because the
connect timeout covers the handshake. As in Exception 2, only a peer that
completes the handshake can show the real bound working.

Regression guards (plugin-side, `tests/Unit/OmdbApiTest.php`):
`test_swoole_loop_reroutes_https_dispatch_to_the_blocking_curl_transport`
(routing), `test_default_event_loop_still_uses_the_async_transport_and_never_curl`
(no cURL off the Swoole loop), and
`test_curl_fallback_pins_https_only_bounded_verification_honoring_options` (a
source pin on the `CURLOPT_TIMEOUT`/`CONNECTTIMEOUT`/protocol/TLS options). No
guard in either tree shows the bound firing. The measurement above is the
evidence for that, and it should be taken again whenever `performCurlRequest()`
changes.

---

## Exception 11 — segment-tree snapshot scan and the slot-ledger admission (local metadata, `TranscodeManager`)

| | |
|---|---|
| Site | `src/Media/Transcoding/TranscodeManager.php::scanInFlightTemps()` — one `glob()` of `{segmentDir}/*` for the job directories, one `filemtime()` per job directory, and, for each job directory that is recent enough to hold a live temp, two plain `glob()` calls (the base and the prewarm pattern, no `GLOB_BRACE`). Symlinked entries are skipped before any glob or stat. The per-temp `filemtime()`/`unlink()` in `purgeDeadInFlightTemps()` and the one-directory `glob()` in `liveEncodeExistsFor()` are the same class of call. Every dead temp considered by `purgeDeadInFlightTemps()` pays two `realpath()` calls in `isInsideSegmentRoot()` (the cache root and the temp's directory, re-resolved on every call) before the decision; a temp outside the root also costs one logger warning and is skipped. The unlinks happen only for temps inside the root: each such temp is unlinked, then gets one sidecar `glob()` of `<temp>.*`, and each sidecar found costs two more `realpath()` calls and is unlinked only when it is inside the root. |
| Reached from | (a) The on-demand HLS segment path makes its **launch decision** through `admitSegmentLaunch()`, which is the slot ledger (`EncodeSlotLedger`, file `<segmentDir>/.encode-slots`). It is NOT a scan. The prewarm budget is a ledger rule as well. (b) The snapshot scan (`inFlightSnapshot()` → `scanInFlightTemps()`) runs from `reconcileInFlightSegments()` at most once per 1 s, for the dedup view, and from the reaper and prune paths. It no longer decides admission. Runs on an HTTP worker, one of the 14. |
| Why it is sync | The scan reads local segment-cache metadata only. It has no network I/O. PHP has no non-blocking directory-listing or `stat` primitive, so the scan cannot be made async without a worker pool. The snapshot is refreshed at most once per 1 s window (`inFlightSnapshot()`). The **admission** path does not scan under the lock. Under the lock it takes one non-blocking `flock(LOCK_EX | LOCK_NB)` on a separate lock file (`<segmentDir>/.encode-slots.lock`), retried within a 10 ms bound (see Bound), then reads the ledger (`<segmentDir>/.encode-slots`), and replaces it through a temp file and `rename()`, so a reader under the lock never sees a short file. The ledger holds one line per live admitted encode (`<token> <wall-stamp> <launched-pid-or-0>`), so it is at most cap lines, plus a few corrupt or expired lines after a crash. A launch's line is released when its own launch has finished (judged by its own pid, not by a sibling's publish or death), when a reaped encode is confirmed gone (see Reap overshoot below), or when it fails to start. Otherwise it expires by age, and a line whose launched pid is still running is kept past its lifetime, up to twice the lifetime. Because the check is one locked read, the cap is hard across W = 14 HTTP workers. The earlier design bounded it only to W x cap (up to 112 in flight at the default cap of 8). That overshoot is removed. The ledger stamp is wall-clock `time()`, because it is compared across processes. The hrtime rule covers intervals inside one process only. |
| Bound | **Admission (the ledger).** The lock is taken with `flock(LOCK_EX | LOCK_NB)` and retried for at most **10 ms** in steps of at most 2 ms (`EncodeSlotLedger::LOCK_BUDGET_MICROSECONDS` = 10 000 µs, `LOCK_RETRY_SLEEP_MICROSECONDS` = 2 000 µs). So one locked access blocks the event loop for at most 10 ms, however long another worker holds the lock. If the lock is still not held at the end of that budget, admission is refused (fail closed: the caller answers 503 with `Retry-After: 1`), and a release that could not take the lock is deferred to the sweep's retry queue with its token kept. The lock is held only for one read and one rewrite of at most cap + a few lines (about 40 bytes each). **What runs under the lock:** one `read` of the ledger, the in-memory rule, and at most one rewrite (a temp-file `write` and a `rename()`). **No directory listing runs under the lock.** The crash-leftover sweep, which removes `.encode-slots.<hex>.tmp` files older than the lifetime, does one `readdir` of the cache root. It runs AFTER the lock is released, after a rewrite, and at most once per lifetime per worker (`EncodeSlotLedger::removeStaleTempsWhenDue()`). It is one listing on the event loop, outside the lock, and it is not measured. A line expires by age after `ffmpeg.segment_max_wall_seconds` + 30 s (`EncodeSlotLedger::LIFETIME_MARGIN_SECONDS`), so a crashed worker's line costs one slot for at most that long. A line whose launched pid is still running is kept past that age, up to twice the lifetime (`EncodeSlotLedger::HARD_CEILING_FACTOR`). Only ESRCH on that pid's signal-0 probe reads as gone. EPERM, any other errno, and a missing posix extension read as running. **Reap overshoot (the new maximum).** A kill sends TERM, and the process can keep running through the registry's grace. Its slot is therefore NOT freed at the TERM. It is freed when the registry confirms the key's processes are gone, through the settled callback. A confirmed settle needs every process group of the key observed gone: `kill(-pgid, 0)` returns ESRCH. EPERM (a member this process may not signal) and any other result read as alive, and a missing posix extension reads as alive too, so nothing is confirmed without an observation. For a SIGNALLED reap (`kill()`, `killGroup()`, or a stall or wall-clock reap), that observation is taken at a grace tick after the SIGKILL, never at the TERM. For a launch that was NEVER signalled (a watchdog-held launch released with no TERM) and is found dead by a sweep, the settle is taken at that sweep, and only when its group is observed gone the same way. Nothing was sent to it, so nothing can have been killed. A group that survives the KILL (for example a D-state process) keeps its slot until the hold bound. A launch whose identity cannot be checked (`/proc` unreadable at the reap) is never settled confirmed. Each reap settles on its own: an earlier unconfirmed reap keeps its tokens, even when a later reap of the key confirms. For a confirmed kill the overshoot is **zero**: the cap counts the process until it is dead. For an unconfirmed kill (the hold bound passed while a launch could still run, or its identity cannot be checked), the slot is kept until its line ages out. That is the lifetime after admission when the launch's pid is dead, and up to twice the lifetime while the pid runs. The residual overshoot is one case only. The launch's leader pid has exited while a member of its group still runs past the lifetime. That is at most the number of unconfirmed reaps, and it ends when the `timeout` wrapper (`ffmpeg.transcode_timeout`) kills the group. **Clock.** The stamp is wall-clock `time()`. A backward step is safe: a stamp more than 5 s ahead of the clock is clamped to now, so the line is kept and treated as fresh. A FORWARD step makes live lines look older than they are. They then expire early, and the cap can be overshot by the encodes they belonged to while those encodes still run. **Durability.** The ledger is replaced by `rename()` with no `fsync()`. A worker crash mid-write leaves the previous ledger, which fails closed. A power loss can roll the file back to an earlier version, which undercounts live encodes until their lines age out. Not measured. If the lock cannot be taken (flock unavailable, or the file cannot be opened or written), admission is refused, which is fail-closed: the caller answers 503, and the failure is logged once per outage. **Not measured:** the lock wait under real cross-worker contention, and the `readdir` cost on a cache root with many job directories. **Owner decision:** none for the lock. It is bounded at 10 ms, and a refusal is fail-closed. **Snapshot scan (reconcile, reaper, prune):** There is no timeout, because local metadata has none. The work is bounded instead. (1) One `filemtime()` per job directory. (2) A job directory older than the temp death bound (`ffmpeg.transcode_timeout` + 300 s) is **skipped** without a glob, because no temp inside it can be younger than that bound. (3) The purge stands down entirely when the wrapper timeout is 0, so the scan does no more work than a full-tree glob would. |
| Cost | Scales with the number of job directories (one stat each) plus the files of the **recent** directories only. The shipped default cache holds 8 GiB, so the job count is the operator's to bound. Measured below. |

### Measurement (2026-11-17, synthetic tree, the real private method)

Driven by reflection on `TranscodeManager::scanInFlightTemps()` with the shipped
`transcode_timeout` (7200 s), on a dev host (64 cores, load ~15, PHP 8.3.6 CLI). The
tree holds 400 job directories with 40 segment files each. Median of 25 calls:

```text
400 job dirs, all old (mtime 1 day ago), 5 with a live temp   median 3.6 ms  p90 3.7 ms
400 job dirs, all recent (live temp each), 16 000 files       median 36.7 ms p90 37.0 ms
```

The launch decision no longer scans, so this measurement now bounds the reconcile tick and the reaper only. Without a cache, a scan would cost one per reconcile, at most one per second. At
about 400 job directories that were all active inside the death bound (the second row,
a rare shape), each uncached scan costs about 37 ms of one worker. Extrapolated linearly (not measured), 1 000
recent job directories would cost about 90 ms per scan. The scan is therefore cached per
worker for a 1 s window (`inFlightSnapshot()`), for the reconcile and reaper reads. Admission does not use it. The launch count is the slot ledger, which every worker reads under a lock, so no other worker's launch is seen with lag.

---

## Exception 12 — encode watchdog reads: `/proc/<pid>/stat` and the `-progress` tail (`SegmentProcessRegistry`)

| | |
|---|---|
| Site | `src/Media/Transcoding/SegmentProcessRegistry.php` — `defaultProcStatReader()` (one `is_readable()` + one `file_get_contents()` of `/proc/<pid>/stat`), `lastOutTimeMicros()` (one `fopen()`, `fstat()`, `fseek()` and a bounded `stream_get_contents()` of the last 8 KB of an encode's `.prog` file), and `progressSignal()` (one `filemtime()`). Also the MPEG-TS branch of `defaultProgressProbe()`, which runs for a temp with no `-progress` file: one `glob()` of `{tmp}*` (a listing of the temp's job directory) and one `filesize()` per match. Also `defaultGroupMembersProbe()`, the group-membership scan (`scandir('/proc')` and one `file_get_contents()` per process on the host, returning PID => start time for each non-zombie member of the named groups). It runs in `sendTerm()`, once per tracked leader group whose identity is verified, before the TERM. Also `cleanTemps()` / `defaultTempCleaner()` (per temp: `file_exists()`, `unlink()`, and one `glob()` of `{tmp}.*` with an `unlink()` of each match). Also `defaultProcessSignalSender()`, the per-PID KILL. When `posix_kill` is absent it falls back to a `shell_exec()` of `kill`. That fallback is new on this branch. The group-alive and liveness probes (`kill(-pgid, 0)` and `kill(pid, 0)`, one syscall each, read through `defaultSignalZeroProbe()`) read ESRCH as gone and every other result as alive, EPERM included. Without posix a group reads as alive, so nothing is confirmed for it, and a PID falls back to `/proc/<pid>` existing while `/proc` is readable. With neither posix nor a readable `/proc`, a PID reads as alive. Neither probe shells out. The group-signal fallback in `defaultSignalSender()` (a `shell_exec()` of `kill`) already existed on master. |
| Reached from | (a) `SegmentProcessRegistry::sweep()`, driven by the per-worker 5 s timer and the request-throttled 1 s sweep in `TranscodeManager`. Each live tracked encode costs about two `/proc` reads and one progress read per sweep (an MPEG-TS encode has no progress file, so its read is the job-directory listing above). The SIGKILL step (`sigkillMembers()`, with `defaultProcessSignalSender()`) also runs from `sweep()`, so the request-throttled sweep can reach it. A stall or wall-clock reap inside `sweep()` (`signalOrphanForStall()`, which TERMs a tracked launch the watchdog judged), and the TERM of an orphan in `sweep()`'s orphan loop, each call `sendTerm()`. So the membership scan also runs from `sweep()`, once per such reap, and the throttled sweep runs on the request thread (see the cost below). (b) **The request path.** `SegmentProcessRegistry::kill()` and `killGroup()` call `sendTerm()`, so the membership scan runs once per tracked key that is killed. The callers are the connection `onClose` in `HttpHandler` and the `HTTP_CANCEL` handler in `RelayConsumer`. A kill that finds nothing tracked returns before any scan. (c) **The request path, temp cleanup.** `kill()` calls `reapTracked()`, which calls `cleanTemps()` at once when no PID is alive, no unchecked leader's group is alive, and the snapshot has no member or is unknown (null). So a kill of a key with nothing left runs one `glob()` and one `unlink()` per temp on the request thread. |
| Why it is sync | `/proc` is a kernel pseudo-filesystem, and a `.prog` file is local segment-cache metadata. Neither has a network path. PHP has no non-blocking file or `stat` primitive. The kill path does not wait for a process to exit. Its synchronous work is the membership scan and, for a key with nothing left alive, the temp glob and unlink. The SIGKILL step runs later from a sweep. |
| Bound | The progress read is bounded to 8 KB (`PROGRESS_TAIL_BYTES`), whatever the encode's length. The `/proc` read is one line. The membership scan is bounded by the host's process count, and it runs once per reap, not once per PID. A reap is a kill of a tracked key (row (b)), or a stall, wall-clock or orphan TERM inside `sweep()` (row (a)). The temp glob is one directory listing per temp, and it matches only `{tmp}.*` for that one launcher's temp. The MPEG-TS progress glob is one listing of the temp's job directory per live MPEG-TS temp per sweep. A job directory belongs to one job, and every rendition and every audio group of that job writes into it, flat, with no subdirectory (`{segmentDir}/{jobId}`). Its listing is therefore bounded by (renditions + audio groups) × the segments produced so far, plus the job's playlists and init files. It is not bounded by one rendition's length alone. Segment names are `seg-v{rendition}-NNNNN.ts` for video and `seg-{audio}-NNNNN.ts` for an audio-only group (for example `seg-a0-NNNNN.ts`). At the 6 s default, a 2-hour title has 7 200 / 6 = 1 200 segments per stream. The live-temp count is capped by `server.hls.max_concurrent_segments` (8 by default). That cap is box-wide, not per worker: it counts the live admitted encodes of all jobs and all workers (the slot ledger, `admitSegmentLaunch()`, Exception 11). Each worker's sweep reads only the temps it launched, and the cap bounds all of them together. On non-Linux there is no `/proc`. Every leader is then unchecked (no start time was recorded), and `sendTerm()` takes a null membership snapshot without running the membership scan. The SIGKILL step logs one warning per registry and sends nothing. Each launch's temp and cap slot are held after the grace while that launch's process group still exists (`kill(-pid, 0)`, which also sees an unreaped zombie leader whose group has no other member), up to `transcode_timeout` after the TERM. A PID that is alive but no longer leads a group does not hold the launch. The bound is measured from the TERM, not from registration. TERM still goes out. An unchecked leader (for example one that exited between `shell_exec()` and `register()`, or any leader when `/proc` is absent) is held after the grace while its own process group still exists. That is checked with `kill(-pid, 0)` through the injectable group-alive probe, up to the same bound, and the temp and cap slot kept are that launch's own. Nothing is KILLed in that group, because its members were never snapshotted. In a record with a membership snapshot, a verified leader's temp is released at the grace, once its group has been KILLed or the leader is gone. If its identity cannot be read at the grace (`/proc` unreadable, or a malformed stat line), its temp is held up to the same bound, because the KILL skips an unknown process and it may still run. **A launch found dead before any signal** (never TERMed, so this is not a grace tick) is held while its process group is still observed alive (`kill(-pid, 0)`, the same probe the grace uses). Its temps and its record stay, and so does its cap slot. The rule, per pass of `sweep()`: (i) when the group reads gone, the temps are removed and the record drops at that pass, and the settle is confirmed (the first observation, if the group is already empty, is the same case, so no launch without group members waits); (ii) while the group is alive, the temps and the record are kept, and the settle waits with them; (iii) when the group reads gone at a later pass, the temps are removed and the settle is confirmed; (iv) when the hold bound (`transcode_timeout`, measured from the first pass that saw the leader dead) passes with the group still alive, the temps are removed and the settle is unconfirmed. The group was never signalled, so nothing is KILLed here. The reason for the hold: the registered leader is the `timeout` wrapper (`setsid timeout … sh -c '… && mv -f <tmp> <out>'`), so the publishing shell is its child and can outlive a `timeout` killed from outside. Its `mv` and CMAF rebase need the temp path, so removing it while the group runs is what would let a publish succeed or fail unobserved. A window remains only for an encode that had not yet created its output at the moment its group was observed gone, and that window is not measured. The `releaseAfterWaitTimeout()` dead branch (a launch released after its poll with its leader already dead) still drops the record and removes its temps at once, without this hold. That path is not changed here and is not covered by the rule above. |
| Cost | Measured below. The CMAF sweep cost is linear in this worker's live encodes, and it is below a millisecond at the default ceiling. An MPEG-TS sweep adds about 0.62 µs per job-directory entry for each live MPEG-TS temp (measured below: 747 µs for 1 201 entries). The entry count is that of the whole job, so a multi-rendition job costs more (worked example below). At the box-wide ceiling of 8 live temps, a 4 800-entry job costs about 24 ms per sweep. The membership scan is linear in the host's process count, and it is about 31 ms on the dev host. It runs once per reap (see below). That, plus the temp glob for a key with nothing left alive, is the residual synchronous cost of a reap. |

### Measurement (2026-11-17, real private helpers, median of 500 calls)

```text
progress file 405 KB (3 000 blocks), 8 KB tail read          22.1 us  (p90 22.4 us)
progressSignal (mtime + tail), one temp                      22.6 us  (p90 22.8 us)
progress probe, one temp                                     26.6 us  (p90 26.8 us)
/proc/<pid>/stat read                                        21.5 us  (p90 21.7 us)
```

At the default box-wide ceiling of 8 live temps, one CMAF sweep is at most about 8 × (27 + 22 +
22) µs, or under 0.6 ms, every 1 to 5 s.

MPEG-TS progress glob (the `glob()` and `filesize()` loop of `defaultProgressProbe()`'s
MPEG-TS branch, run as a standalone copy, one temp with no progress file). The directory
holds 1 200 segment files and the temp, which is 1 201 entries:

```text
job dir with 1 201 entries, one temp     median 747 us   p90 753 us  (200 calls)
```

Worked example, the worst case for one job. Take a 2-hour title with 3 video renditions and 1
audio group, all fully produced, in MPEG-TS. Each stream has 1 200 segment files, so the job
directory holds 4 × 1 200 = 4 800 segment files. Its playlists add a few dozen more entries,
which does not change the order of magnitude. Scaled linearly from the measurement (747 µs for
1 201 entries, about 0.62 µs per entry), one live MPEG-TS temp of that job costs about 3 ms per
sweep. At the box-wide ceiling of 8 live temps, one sweep is about 24 ms. The throttled sweep in
`watchdogTick()` runs on the request thread at most once per second, and the 5 s timer adds one
more sweep per tick. An earlier figure of about 6 ms assumed one rendition's
1 200 entries, so it understated a multi-rendition job. The listing grows with the renditions and
audio groups, not with the encode's run time. It is not cached, because a cached progress token
would look frozen and trip the stall reap.

### Kill-path measurement (2026-11-17, real private helper, median of 60 calls)

The membership scan (`defaultGroupMembersProbe()`, one leader, no member matched) reads
one `stat` line per process on the host. Dev host: 64 cores, load ~15, PHP 8.3 CLI.

```text
1 402 processes on the host, one leader     median 31.5 ms   p90 32.5 ms
```

This is the one synchronous cost left on the kill path. It runs once per tracked key killed,
on the request path. The same scan also runs once per stall, wall-clock or orphan TERM inside
`sweep()`, which the throttled sweep on the request thread can reach. A group with a video and an
audio encode therefore costs about 2 scans when both are killed.
The scan's cost is linear in the process count, so a busier host costs more per kill. The
rate of kills is bounded by the tracked encodes, not by connections. A kill that finds nothing
tracked does no scan. The earlier design waited up to the 0.5 s grace per PID on this path,
and that wait is gone.

Mitigation not yet built: one scan per `killGroup()` call, covering all of the group's
leaders, with each leader's members filtered by its own group id. It would cut a 2-key kill
from about 63 ms to about 32 ms, and it is the next step if the kill rate matters on a target host.

---

## Exception 13 — persisted ffprobe cache (`ProbeCache`, perf #11)

| | |
|---|---|
| Site | `src/Media/Transcoding/ProbeCache.php` — `read()` (one `is_file`, `filesize`, `file_get_contents`), `write()` (`trustFailure()`'s one `lstat`, then `fopen 'xb'`, `chmod`, `fwrite`, `rename`; when the directory is missing, `recreate()` adds one `is_dir` and one `mkdir` and re-runs the location check, and a failed `mkdir` holds the next recreate back for `RECREATE_BACKOFF_SECONDS` = 60), `trustFailure()` (one `lstat` per call, plus the device-and-inode compare; only when the device or inode changed, one `chainFailure()` walk for the adoption check), `createIfSecure()` (the `nearestExisting()` loop, one `lstat` per level from the path up to the nearest existing one; then `realpath()` and one `stat` per level of that realpath up to `/`; and at most one `mkdir`, at container build only), and `pruneIfDue()` then `prune()`, which runs from a Workerman timer started by `TranscodeServicesProvider` (`startPruneTimer()`), never from a request. `pruneIfDue()` adds one `fopen`, a non-blocking `flock`, a `filemtime` and a `touch` on `.prune.lock` per interval, shared by all workers. Also `src/Media/Transcoding/FfmpegRunner.php`, `probeFileStamp()`: one `is_file`, one `realpath()` and one `stat` of the input path, on every call (see below) |
| Reached from | `FfmpegRunner::probe()` on an in-process memo miss. That is on the HLS request path (`TranscodeController` → `TranscodeManager::ensureHlsJob()`, which probes the source) and on `SubtitleController`; the scanners reach it too. The ffprobe run itself is not in this entry: it already goes through the coroutine-aware `runProbeCommand()`. `FfmpegRunner::probeFileStamp()` runs before the memo lookup, so it runs on every `probe()` call, memo hit or miss. |
| Why it is sync | A probe result is one small local JSON file, at most 64 KiB. Its cost is page-cache bound. A non-blocking file API is not available here: the Swoole file hook would move the same syscalls to a thread pool, which costs more than the read. The expensive part, the ffprobe fork, is already non-blocking. |
| Bound | Entry: `ProbeCache::MAX_ENTRY_BYTES` = 65536. `read()` checks `filesize` before it reads, and `write()` checks the encoded length before it writes a byte. Directory: prune runs only while the `.json` count is above `MAX_ENTRIES` = 10000, and then evicts down to 9000. A directory at or below 10000 entries has no `.json` entry evicted (stale temp files are still removed). Prune pass: at most `PRUNE_SCAN_LIMIT` = 20000 readdir names are read, and each `.json` or `.tmp` name among them costs one `filemtime`. Above that count, eviction sees only those names, in readdir order. It is therefore not a global oldest-first, and it converges over successive ticks. At most `PRUNE_DELETE_LIMIT` = 1000 unlinks. The first failed unlink, of a stale temp or of an entry, ends the pass at once: no further eviction and no rescan. One pass runs per `PRUNE_INTERVAL_SECONDS` = 300 across all workers, because a worker takes the lock file and skips while its mtime is within half an interval. Tests: a payload over the bound is refused (`ProbeCacheTest::testAnEntryOverTheSizeBoundIsNotStored`). With 1100 entries at cap 10, one pass unlinks exactly 1000 files (`ProbeCacheTest::testOnePruneIsBoundedToTheDeleteLimit`). A directory at exactly the cap prunes nothing. In-process memo (`FfmpegRunner::PROBE_MEMO_LIMIT` = 512): this is a count of entries, not bytes. A memo entry has no byte bound, because the 64 KiB bound covers disk entries only. Location check: `trustFailure()` is one `lstat` per call. `createIfSecure()` and `recreate()` (build, and a removed directory only) do the `nearestExisting()` `lstat` per level of the path, one `realpath()`, and one `stat` per level of that realpath. All of it is bounded by the path depth. The adoption check (a changed device or inode, once per change) does the same walk. `probeFileStamp()` does one `realpath()` and one `stat` per call, bounded by the path depth too. |
| Default | Off. `config/ffmpeg.php` sets `probe_cache_dir` to empty unless `PHLIX_PROBE_CACHE_DIR` is a non-empty absolute path. With it unset, no `ProbeCache` is built, so none of this entry runs: no `read`, no `write`, no `mkdir` and no prune timer. The in-process memo is the only cache. It is opt-in because ffprobe tags are personal metadata that the cache writes to disk, even at mode 0600, and a first scan can write up to about 655 MB in the worst case (10000 entries of 64 KiB each). The memo-only path loses only cold-start speed for a non-racy file: each worker probes it once after a start. A racy stamp is the exception, and it costs the same with the cache off as on: `FfmpegRunner::probe()` re-probes it on every call, because a racy result is never memoized (see Cost). The racy-stat guard (`ProbeCache::isRacy()`) is in-process comparison only and adds no I/O. |
| Cost | Measured once on this host, as a one-off benchmark that no test reproduces (ext4, warm page cache, 300 iterations): 60 187-byte entry, write average 237 µs (create, chmod, write, rename), read average 122 µs. Prune of 10 000 entries down to a cap of 9 000: 80 ms wall (this measures a non-default cap; under the default cap of 10 000, a 10 000-entry directory prunes nothing). The prune runs once per 300 s for the whole server, because one worker takes the lock and the others skip, so the worst case is about 80 ms of one worker every 5 minutes. Stale `.tmp` files (older than `STALE_TMP_SECONDS` = 600 s) are unlinked on every pass, whether or not the directory is over the cap. Every pass calls `filemtime` on each `.json` name it reads, up to `PRUNE_SCAN_LIMIT`, whether or not the directory is over the cap, because the ages are needed to choose what to evict. Only the unlinks are gated: `.json` entries are unlinked only while the count is over the cap. Racy stamps (`ProbeCache::isRacy()`: a mtime or ctime at most `RACY_WINDOW_SECONDS` = 2 s older than now, or ahead of now by no more than `MAX_FUTURE_SKEW_SECONDS` = 86 400 s) are never persisted and never memoized, so `FfmpegRunner::probe()` runs ffprobe on every call for such a file, and that call makes no disk-cache `read()` at all (neither the memo nor the disk entry answers a racy stamp). This is the same with the disk cache on or off. A stamp further ahead than the cap is not racy when it is probed: it is persisted and memoized like an old one, so that probe costs one launch, as any file does. That probe does not bound the cost, because the stamp becomes racy later. The racy test runs again on every call, so a stamp that was beyond the cap when probed is racy from `stamp - MAX_FUTURE_SKEW_SECONDS` onward, and each `probe()` call from then until the clock passes `stamp + RACY_WINDOW_SECONDS` runs one ffprobe launch (a process fork, not in this entry's I/O). That window can open at any offset after the probe, because it is set by the stamp, not by the probe time. Example: a stamp two days ahead (172 800 s), probed at t0, is racy from t0 + 86 400 s to t0 + 172 802 s, so each `probe()` call in that span launches ffprobe. For a stamp within the cap when probed, each `probe()` call runs one ffprobe launch until the clock passes the stamp plus `RACY_WINDOW_SECONDS`, at most 86 402 s (`MAX_FUTURE_SKEW_SECONDS` + `RACY_WINDOW_SECONDS`) after the probe. A stamp in the past stops being racy 3 s after it is written, so only a stamp ahead of the clock carries this cost. Per segment build, the software path (`FfmpegRunner::buildSegmentCommand()`) costs: an SDR source with `require_hdr_tone_map` unset, one launch (from `needsToneMapping()`); an HDR source with it unset, two launches (`needsToneMapping()`, then `getToneMappingProfile()`); with it set and a threaded `tone_map_filter` present, none; with it set and no threaded filter, one (`getToneMappingProfile()`). The hwaccel path (`FfmpegRunner::assembleHwaccelSegmentCommand()`) costs one launch for an SDR source with the flag unset, and for an HDR source with the flag unset it costs two launches only when the encoder is not HDR-capable (on an HDR-capable encoder the `needsToneMapping()` launch is the only one). With the flag set it costs none when the threaded filter is present, and one without it. `AbrLadder` builds a separate `seg-v{V}` segment set for each rendition, so each per-segment count above is repeated for every rendition in the ladder. Example: a 2-hour film at 6 s per segment has about 1 200 segments per rendition. One pass that builds all of them inside the window costs about 1 200 launches per rendition for an SDR source, and about 2 400 for an HDR source on the software path with the flag unset. The time bound is the racy window above, and the per-segment cost is paid only while that window lasts: at most 86 402 s after the probe for a stamp within the cap when probed, and from `stamp - MAX_FUTURE_SKEW_SECONDS` to `stamp + RACY_WINDOW_SECONDS` for a stamp beyond it. |
---

## Exception 14 — trickplay local metadata reads (`TrickplayController`, `TrickplayArtefacts`)

| | |
|---|---|
| Site | Local filesystem metadata under the trickplay root, on two paths. Request path (`TrickplayController.php`): `hasBif()` calls `filesize()` (line 194). `resolveArtefact()` calls `realpath()` (line 364), and `serveArtefact()` calls `stat()` (line 418). The constructor's `realpath()` (line 108, in `resolveRoot()`) runs once per process per configured root, memoised, so it is not a per-request call. Background path (`TrickplayArtefacts.php`): `isComplete()` reads `timeline.json` whole (`timelineGeneration()`, line 140), two stamp files (`readStamp()`, line 192) and the BIF header and terminator (`bifIsWhole()`, line 231). |
| Reached from | Request path: `hasBif()` runs on the item-detail request path (`MediaItemController.php:612`). `isComplete()` is not reached from any request. The only callers are: `LibraryScanWorker::start()` installs `Timer::add()` (`LibraryScanWorker.php:504`), which calls `runOnce()` once per tick; for a `media_assets` job, `runOnce()` calls `MediaAssetBackfill::reenqueueLibrary()` (`LibraryScanWorker.php:312`); `reenqueueLibrary()` pages the library in pages of 500 (`MediaAssetBackfill.php:128`, `PAGE_SIZE = 500`) and calls `hasArtefacts()` for each item (line 147), which calls `isComplete()` (line 221); the backfill script calls `isComplete()` as well, from the CLI. |
| Bound | Per request: a fixed number of metadata calls, with no loop over items. Per item in the background path: a timeline read (60 entries, about 4 KB now that each entry carries its generation), two small stamp reads, a 72-byte BIF read and one `stat()`. The per-item loop is bounded by the library's item count and has no cap per tick. A single `reenqueueLibrary()` call walks the whole library inside one tick, so the event loop is held for the length of that walk, and each item does blocking reads. Measured before the generation stamps, on a warm local cache: realpath, stat and filesize together about 10 µs; a timeline read and decode about 54 µs. Those figures were not re-measured after the stamps. |
| Timeout | **No timeout is enforced.** A stalled network mount under `transcode_dir` would block the worker for as long as the kernel waits. The bound above assumes a local disk. This entry records the calls. It does not claim the register's rule (an enforced timeout) is met; the owner decides whether to keep the local-disk assumption or move these calls off the event loop. |

---

## Exception 15 — detached segment-cache sweep launch (`TranscodeManager::launchSegmentCacheSweep()`, registered 2026-11-18)

| | |
|---|---|
| Site | `src/Media/Transcoding/TranscodeManager.php::launchSegmentCacheSweep()` — one `exec()` of a backgrounded shell command: `nice -n 19 <php> scripts/sweep-segment-cache.php <segment-dir> <max-bytes> <max-age>` followed by `>/dev/null 2>&1 & echo $!`. The walk itself runs in that child process, which is not waited on. Reached through `sweepSegmentCache()`. |
| Reached from | (a) The transcode stale-job reaper tick on the background-timers fork (`count = 1`, Exception 9). (b) The 503 path in `HlsController` and `DashController` on the HTTP workers (14 by default). Both pass the per-worker throttle, so the launch runs at most once per 10 s (`SEGMENT_CACHE_SWEEP_INTERVAL_NS`) per worker. |
| Why it is sync | `exec()` is a synchronous PHP call, and the resident worker has no non-blocking process-spawn primitive. The call returns when `/bin/sh` has forked the background job and printed its PID, so it stays on the event loop for that duration. The walk that used to run here is now in the child process, which removes the full-tree stall from the event loop. |
| Bound | Structural, not timed. The shell does not wait for the job. The command redirects stdout and stderr only (`>/dev/null 2>&1`), so `exec()` is not held open by the walk. Stdin is not redirected by the command; it is `/dev/null` only because a non-interactive background job gets it from the shell. The call can block only on the shell's start-up and one `fork()`. No timeout wraps the call, because nothing in it waits. **Status: this is not a timed bound under the rule at the top of this file.** It is accepted only on the structural argument above, and the owner must confirm it. |
| Measurement | **Not measured.** The return time of `exec()` for this command was not timed, so no figure is claimed. The expectation is a shell start plus one fork, which is low milliseconds on an idle host. Under host load, the fork can take longer, and nothing bounds it. |
| Cost and blast radius | Per launch: one `/bin/sh` start and one `fork()` on the calling worker. On the background-timers fork (`count = 1`), a stall delays every other timer on that fork for its duration. On an HTTP worker, a stall costs about 1/14 of HTTP capacity for its duration. Throttle: the reaper timer launches at most once per 45 s (`REAPER_INTERVAL`), and the 503 path launches at most once per 10 s per HTTP worker (`SEGMENT_CACHE_SWEEP_INTERVAL_NS`). **Not covered by this entry:** the in-process fallback. If the launch is refused (no `exec`, a missing `nice`, `php`, sweep script or `vendor/autoload.php`, or no PID printed), `sweepSegmentCache()` runs `sweepSegmentCacheNow()` in the calling process, with no timeout. Two paths reach it: the HTTP 503 path (`HlsController` and `DashController` on a segment-cache-full error) runs it on the HTTP worker's event loop; the reaper path (`startReaperTimer()`, every 45 s) runs it on the background-timers fork (`count = 1`), where it stalls the other timers on that fork rather than HTTP. That full-tree walk is synchronous and has no timeout. |
| Regression guards | `tests/Unit/Media/Transcoding/TranscodeManagerRound2Test.php`: `testDetachedLaunchCommandHasTheExpectedArgvShape` (argv shape through the exec seam, nothing spawned), `testMissingSweepScriptFallsBackToTheInProcessWalkWithoutSpawning` and `testMissingAutoloaderFallsBackToTheInProcessWalkWithoutSpawning`, and `testDetachedLaunchReclaimsInTheBackground` (the only real spawn; timing-tolerant, 60 s bound). |

---

## Exception 16 — stream-probe enqueue lock on the playback-info request path (`MediaAssetJobStore::acquireStreamLock()`, registered 2026-11-18)

| | |
|---|---|
| Site | `src/Media/MediaAsset/MediaAssetJobStore.php::enqueueStreamProbe()` takes `acquireStreamLock()`: `flock(LOCK_EX \| LOCK_NB)` retried in a loop, with `usleep(1000)` between attempts, on the `.streams.lock` file. **Under the lock, exactly this runs:** (a) the fresh-sentinel recheck (one `stat`); (b) for a first attempt whose stale sentinel listed a pending file, `file_exists()` on each listed exact name, then a sentinel refresh (`touch`); or, for a retry, `unlink()` of each listed exact name (normally zero or one); (c) the job write (temp-file write plus `rename()`); (d) the sentinel `touch`. **Outside the lock, unlocked, before it is taken:** the directory listing for a stale sentinel (playback path) and the directory listing for a retry (worker path). No listing runs under the lock. |
| Reached from | `StreamProbeScheduler::scheduleIfLegacy()` → `MediaItemController::getPlaybackInfo()` and `WebPortalRouter::getPlaybackInfo()`, for an item that matches the legacy trigger and has no FRESH sentinel (a fresh sentinel returns before the lock is taken). The worker's retry path (`MediaAssetWorker::requeueStreamJob()`, on the worker timer, not a request) reaches the same lock. |
| Why it is sync | The lock serialises the check and the write across PHP processes, which is what keeps one pending probe per item. The stream lock has no async equivalent in the Swoole runtime mask. |
| Bound | **Lock wait:** hard deadline `MediaAssetJobStore::LOCK_BUDGET_MS` = **10 ms**, tracked in `hrtime`. Each pause is `usleep(1000)`, so the overshoot is at most one 1 ms slice. On contention the enqueue is not written and throws `ERROR_LOCK_BUSY`. Non-blocking attempts only; no unbounded `flock(LOCK_EX)`. **The unlocked listings are NOT bounded by the 10 ms budget:** each is one uncapped, names-only `glob()` of the stream-probe backlog, with no timeout. **Worker retries:** a retry that gets `ERROR_LOCK_BUSY` is held in memory (`MediaAssetWorker::$deferredRetries`, capped by `DEFERRED_RETRY_CAP` = 16) and retried at the top of the next tick. So each tick makes at most 16 lock attempts (16 × ≤ 11 ms) and at most 16 listings from retries. The worker's retry waits are bounded by that deferral count, not by time. |
| Cost and blast radius | Playback path: per legacy-item playback with no fresh sentinel, one `flock` plus one small write, and at most ~10 ms of lock wait on one HTTP worker when the lock is busy (about 1/14 of HTTP capacity for that duration). Stale-sentinel case: one unlocked listing, at most once per item per `MediaAssetJobStore::SENTINEL_TTL_SECONDS` (3600 s) while its job is pending, and then uncapped in time. Worker timer: up to 16 × (≤ 11 ms lock wait plus one listing) per tick, on the worker's fork. The lock is never held across a listing. |
| Measurement | **Not taken.** The 10 ms lock bound is structural (the deadline loop), not measured under load. The cost of the unlocked listing on a ~61k-entry backlog is unmeasured. The request-path listing has no timeout and is not claimed bounded. |
| Regression guards | `tests/Unit/Media/MediaAsset/MediaAssetJobStoreIdempotencyTest.php`: `testAFreshSentinelEnqueueDoesNotNeedTheLock` (no lock on the fast path), `testAStreamEnqueueFailsFastWhenTheLockStaysBusy` (busy lock throws within 100 ms, writes nothing), `testAStaleSentinelScanFindsAPendingJobBeyondTheWindow` (the unlocked listing still finds a pending job), and the write-order tests (`testAFirstEnqueueWritesTheJobBeforeTheSentinel`, `testARetryRemovesTheOldJobBeforeWritingTheReplacement`). `tests/Unit/Media/MediaAsset/MediaAssetStreamProbeWorkerTest.php`: `testABusyLockOnARetryKeepsTheJobPendingForTheNextTick` (a deferred retry keeps its count). |

---

## Exception 17 — Last.fm API POST over PHP streams (`LastfmApi::defaultHttp()`, registered 2026-12-02, S-server-metadata-24)

| | |
|---|---|
| Site | `src/Server/Integrations/Lastfm/LastfmApi.php::defaultHttp()` — one `@file_get_contents()` POST per API call through a `stream_context` whose `http` section sets `timeout` to **10** and `ignore_errors` to **true**. The context carries **no `ssl` section**, so TLS verification rides PHP's default posture (peer verification on, platform CA store). The runner parses the status from `$http_response_header[0]` and reports `0` when the transport itself failed; the `@`-suppression plus `ignore_errors` keeps a failed transport from warning and lets 4xx/5xx bodies through as ordinary reads for `call()` to judge. |
| Reached from | `LastfmApi::call()` for every API method: `auth.getSession`, `track.updateNowPlaying`, `track.scrobble`. In-repo legs: the admin OAuth connect flow — `GET /api/v1/oauth/lastfm` and `GET /api/v1/oauth/lastfm/callback?token=` (`src/Server/Core/Application.php`, AdminMiddleware-gated; the client is built per request there, coordinates ≈ lines 2060–2116 as-at registration, drift with the file) and `LastfmController`'s status/disconnect path, which reaches `getSession`. The callback redirects carry the lowercase marker `?lastfm=connected` or `?lastfm=error`. The `track.*` legs fire from the **external** scrobbler plugin (`Phlix\Plugins\Scrobbler\Lastfm`, dispatching on playback stop), which constructs its own client — not in this repo. |
| Why it is sync | The class is framework-agnostic by design: it talks HTTPS through `file_get_contents` so a test double can swap the HTTP runner (class-header docblock). Making the call async would thread a promise through the client and through the plugin's playback-stop dispatch for a low-frequency control-plane call; that rewrite was declined. |
| Bound | `http.timeout = 10` seconds bounds the connect attempt and **each read wait**, not the whole transfer — the drip caveat of Exceptions 4 and 5 applies unchanged. Responses are small JSON and normally arrive in one read, but nothing caps the byte count of the read: no ceiling, so a drip that keeps each gap under 10 s holds the call open for as long as it drips. **Honest residual: the byte ceiling and total wall-clock cap are absent by omission, not by measurement.** |
| Cost | At most ~10 s per leg. On an HTTP worker (14 by default) inside a coroutine, the stream call yields cooperatively — Exception 2 measured the same class of `file_get_contents` https fetch and a sibling coroutine kept ticking through it; outside a coroutine it freezes its worker for the duration (Exception 2's probes show both shapes, and that the reported hook mask does not tell you which one you are in). The OAuth legs are admin clicks; the `track.*` legs run at plugin scrobble cadence. For observability, since S-server-metadata-24 the client keeps per-class in-body error tallies plus throttled/disconnected latches, so operators can tell "not playing" from "revoked" without scraping logs. |

### Measurement (2026-12-02, birth certificate)

The real `defaultHttp()` closure (invoked by reflection, plain `http://` so TLS does not confound the read-gap bound; the connect completes through the listen backlog so the timed wait is the unanswered read):

```text
php=8.3.37 cli (dev host; swoole stream hooks not in play)
A1 silent-peer  elapsed=10,010.3ms status=0 body_len=0
A2 silent-peer  elapsed=10,010.3ms status=0 body_len=0
C  refused-peer elapsed=0.2ms      status=0 body_len=0
```

The silent peer reproduces the 10 s read-gap bound (measured value = bound plus select granularity); the refused port shows transport failure returning instantly with empty body and status `0`, which `call()` maps to the non-2xx warning arm. On a production HTTP worker the call runs under the installed stream hooks, where it yields instead of freezing (Exception 2's behavioral probe class); this dev-host probe says nothing about coroutine scheduling either way — it measures only the bound's firing. **Retake it whenever the stream options change.**

| | |
|---|---|
| Regression guards | `tests/Unit/Server/Integrations/Lastfm/LastfmApiTest.php`: `testTheDefaultHttpRunnerDeclaresTheBoundedStreamTimeout` (source pin: the `timeout` literal of 10 and `ignore_errors` true are declared, and no `ssl` key exists, which is what keeps this entry's TLS-posture claim honest). No guard shows the bound firing — the measurement above is that evidence. The transport-failure-to-`status 0` mapping inside `defaultHttp()` is likewise guarded only by this measurement. |

---

## Exception 18 — plugin install/update legs: removed from the request path (`HttpInstaller::install()` + `ComposerRunner::install()`, registered 2026-12-02, S-server-plugins-06)

This entry is a **cure record, not an accepted request-path exception**: the legs
finding `phlix-server-plugins-017` measured running inline on the 14 resident HTTP
workers no longer run there at all. They survive only on a marked seat, and the
seat is enforced by mechanism (`InstallExecutionSeat`, default-deny), not by
discipline.

| | |
|---|---|
| Site | `src/Plugins/Installer/HttpInstaller::install()` — download-to-temp (streamed, capped by `MAX_PACKAGE_BYTES`) plus archive extraction (guarded against traversal, capped at 200 MiB expanded) — and `src/Plugins/Installer/ComposerRunner::install()` — one blocking Symfony `Process` composer leg with a 120 s timeout, plus a second 120 s `dump-autoload` fallback if the first fails. Both entries begin with `InstallExecutionSeat::assertBlockingSeat()`, which throws `PluginInstallException` in an unmarked process before any byte is fetched. |
| Reached from | **Before this entry (the defect):** `PluginAdminController::install()`, `PluginCatalogController::updatePlugin()` and `applyUpdates()` ran the whole chain inline on the calling HTTP worker — one admin click could hold a serving worker for up to two 120 s composer legs after an unbounded-by-time download. **Now:** the HTTP handlers only validate, resolve the catalog pin, INSERT one `plugin_install_jobs` row and answer `202 { job: {id, kind, state} }` (plus `GET /api/v1/admin/plugins/jobs/{id}` for status). The legs run exclusively on the count=1 `plugin-auto-update` managed-worker fork — `PluginAutoUpdateWorker::drainQueue()` (5 s timer, batch cap 16) and its daily sweep both wrap every call in `InstallExecutionSeat::runBlocking()` — and from the `plugin:install` CLI command, an operator seat in a one-shot process with no event loop to starve. |
| Why it is sync | Composer and archive extraction have no event-loop form; there is no coroutine API for spawning `Process`. The cure is therefore placement + a hard seat guard, not non-blocking IO. |
| Bound | Unchanged per-leg numbers, now only ever paid on the dedicated fork: download ≤ `MAX_PACKAGE_BYTES`; extraction ≤ 200 MiB expanded; composer ≤ 120 s + fallback ≤ 120 s. The request path is bounded by one INSERT + one audit row. Drain batch ≤ 16 jobs per tick; a wedged `running` row is reaped at worker boot (`reapRunning`). |
| Cost and blast radius | HTTP workers: **zero** blocking plugin work — an attempted inline install would now throw at the seat guard before touching the network. Worker fork: full install/update/composer cost, serialized (count=1), starving nothing that serves requests. CLI: operator chose to wait. |
| Measurement | Not taken — no request path remains to measure; the enforcement probe is the seat guard throwing in the unit suite (`InstallExecutionSeatTest`) and `AdminRoutesTest` pinning `installCalls === 0` at the dispatching fake router. |
| Regression guards | `tests/Unit/Plugins/Installer/InstallExecutionSeatTest.php` (deny-by-default, nesting/throw restore, both entry probes); `tests/Unit/Server/Http/Controllers/PluginAdminControllerTest.php` + `PluginCatalogControllerTest.php` (202 job envelopes; `loader->install` never during the request; `jobStatus` exact byte shapes); `tests/Unit/Plugins/Catalog/PluginAutoUpdateWorkerTest.php` (drain runs jobs with the seat OPEN — probes assert `isBlockingSeat()` inside the legs); `tests/Integration/Plugins/AdminRoutesTest.php` (end-to-end router: `installCalls === 0`). |

---

## Exception 19 — cast control-plane fetches and per-session state polls (`CastApiClient` / `RokuEcpClient` / `RendererControlClient` / `RaopClient` + the three session pollers, registered 2026-12-03, S-server-devices-05)

Casting control is a synchronous LAN conversation: a 5-second, per-session state
poll plus 5-10 s control calls (play/pause/seek/load/teardown), executed inline
on whichever worker holds the session object. Each individual leg already
carried a time bound when this finding was filed — the exception the devices-003
finding actually caught was the RAOP leg, whose 5 s timeout covered only the
connect and left the post-connect read unbounded. This entry enumerates EVERY
cast leg with the bound it ships, records the RAOP read cure, and caps the one
property no per-leg bound controls: how many bounded polls may stack at once
inside a worker.

| | |
|---|---|
| Site — Chromecast | `src/Chromecast/CastApiClient::sendHttpRequest()` — every Cast API call (connect, launch, load, command, status) is one `fopen` over the stream wrapper with http-context `'timeout' => LanEndpointGuard::FETCH_TIMEOUT_SECONDS` (5 s) and a read capped at `MAX_RESPONSE_BYTES + 1` (1 MiB); an oversized body throws instead of buffering. Reached from HTTP request handlers (control) and from `CastSession::getMediaStatus()` inside the 5 s `Timer::add` poll. |
| Site — Roku | `src/Roku/RokuEcpClient::fetch()` — **moved async-first**: under a running event loop inside a coroutine (`preferAsyncHttp()`) the leg goes through `Workerman\Http\Client` with the client's `'timeout' => $this->timeout` (constructor default **10 s**, `$timeout` param) plus a `Swoole\Coroutine\Channel(1)` `pop((float) $timeout)` hard ceiling; off-loop it falls back to a blocking stream fetch under the same 10 s context timeout, read capped at 1 MiB + 1. Reached from control handlers and from `RokuSession::getPlayerState()` inside the 5 s poll. |
| Site — DLNA | `src/Dlna/RendererControlClient::sendSoapRequest()` — blocking SOAP POST, stream-context `'timeout' => 10` s, read capped at 1 MiB + 1, `follow_location=0`. The control-call half of this leg is already accepted as Exception 6 ('the shipped SOAP control timeout'); what is NEW here is the **resident poll**: `PlayToSession::syncFromRenderer()` now drives the same 10 s SOAP leg every 5 s per live session. |
| Site — AirPlay (RAOP) | `src/AirPlay/RaopClient::sendRaw()` — one `fsockopen` per RTSP command under `CONNECT_TIMEOUT_SECONDS = 5`. **The cure:** the connect bound never applies to reads, so `fwrite()+fread(4096)` after a successful connect had **no bound at all** — a device that accepts and then answers nothing pinned the worker. The socket now carries `stream_set_timeout($socket, READ_TIMEOUT_SECONDS)` (5 s default, constructor-injectable), and a `timed_out` read is logged and surfaces as the honest empty answer (`acked=false`, `status=0`). |
| Why it is sync | Cast/Roku/DLNA devices are LAN HTTP/SOAP endpoints addressed from the worker that owns the session; there is no event-loop client for the Chromecast stream API and the DLNA stack predates one. Roku already uses the loop when one exists. The finding's remedy is the honest one the file's header demands: state each bound, close the one unbounded read, and bound the STACK — not pretend the calls vanish. |
| Bound | Chromecast fetch: 5 s + 1 MiB (`FETCH_TIMEOUT_SECONDS` / `MAX_RESPONSE_BYTES`). Roku: 10 s async ceiling (channel `pop`) and/or 10 s blocking context + 1 MiB. DLNA SOAP: 10 s + 1 MiB (Exception 6's number, now also on the poll cadence). RAOP: connect 5 s; **read now bounded at 5 s** (`READ_TIMEOUT_SECONDS`) — was unmeasurable-by-client before this entry. Poll stacking: at most `CastPollBudget::MAX_ACTIVE_POLLS` = **4** blocking polls in flight per worker; an over-cap tick SKIPS (no strike, next tick in 5 s). Per-session health bound: `MAX_CONSECUTIVE_POLL_FAILURES = 3` strikes → `abandon()`/`destroy()` stops the timer, so a dead device costs 3 consecutive bounded fetches, not an eternity of them. |
| Cost and blast radius | One session's bad device: one ≤5-10 s stall per 5 s tick until the 3-strike ladder retires the poller (same drip semantics as Exception 4) — then zero. Worst-case worker stack, previously `live_sessions × bound` (an N-cord pile-up on the 5 s cadence), is now `4 × bound` seconds of simultaneous blocked reads, with excess polls shedding as skips that do not touch strike accounting. Control-path calls keep their per-leg bound unchanged; this entry adds no new request-path latency. |
| Measurement (2026-12-03, birth certificate) | Stall-after-connect harness on this dev host — a one-shot listener that accepts and answers nothing for 20 s, driven pre-fix-identically (`fsockopen(5s)` + `fwrite` + `fread`, no `stream_set_timeout`) and then through `RaopClient` with an injected 2 s read bound: ```text php=8.3.37 cli (dev host) OLD silent-peer  elapsed=20,000.3ms status=none body_len=0 (only ended because the responder chose to close) NEW silent-peer  elapsed=2,002.3ms  result={"acked":false,"status":0} C  refused-peer  elapsed=0.1ms     result={"acked":false,"status":0} ``` The OLD row is the finding: the client had no ceiling of its own — the read ended when the DEVICE decided. The NEW row is the cure firing at the injected bound; the refused-port control shows transport failure returning instantly with the same honest empty envelope. **Retake whenever the RAOP socket choreography changes.** |
| Regression guards | `tests/Unit/AirPlay/RaopClientReadTimeoutTest.php` (NEW: the stall-after-connect pin above as an executable conviction — injected 2 s bound abandons under a 4.5 s wall ceiling while an un-armed read would still be sitting at ~8 s; plus constant-value pins keeping the doc and the code from drifting, and a parse-don't-validate refusal of a sub-second bound); `tests/Unit/Casting/CastPollBudgetTest.php` (cap admits exactly `MAX_ACTIVE_POLLS` then refuses without consuming a slot; release re-opens; `end()` cannot dip below zero); `tests/Unit/Dlna/PlayToSessionTest.php::testPollBudgetExhaustionSkipsTickWithoutChargingStrike` (a skipped tick never reaches the client and charges no strike; the first admitted tick does, and the budget leaves balanced); `tests/Unit/Chromecast/CastApiClientBoundedFetchTest.php` + `tests/Unit/Roku/RokuEcpClientBoundedFetchTest.php` (size-cap arms of the Chromecast/Roku bounds, from devices-001). The 10 s SOAP bound's citation stays Exception 6's; `tests/Unit/Dlna/RendererControlClientTest.php` remains the `@group network` live-renderer file and guards nothing by default. |

---

## Exception 20 — LiveTv guide and playlist fetches over PHP streams (`SdApiClient::request()` / `M3UParser::fetchOneHopViaStream()` / `XmlTvParser::fetchOneHopViaStream()`, registered 2026-12-03, S-server-stream-11)

Three fetch families on the LiveTv admin/scan/tune/guide paths dial external
servers through plain PHP stream contexts on resident workers. Each leg carried
a shipped timeout and byte cap when the finding was filed; what was missing was
this register entry. The finding listed five sites — the two in the HLS relay
island are **gone**: `src/LiveTv/Relay/` was deleted by S-server-stream-10b, and
`grep -rn 'HlsRelayManager\|HlsSegmentPrefetcher' src/` returns zero hits on
origin/master at registration. No exception is kept for them.

| | |
|---|---|
| Site — Schedules Direct | `src/LiveTv/Epg/SchedulesDirect/SdApiClient.php::request()` — every SD call (token, lineup, schedules, programs) funnels through `get()`/`post()` (`:331`/`:344`) into ONE `@fopen()` (`:402`) under a `stream_context` whose `http` section declares `'timeout' => $this->timeoutSecs` (`:381`) with `DEFAULT_TIMEOUT = 30` (`:36`, constructor-injectable, `:77`) and `ignore_errors` true. The context declares no `follow_location`/`max_redirects`, so redirects ride PHP's default policy (at most 2 hops) — unlike the two parser walks below. The response is read through `BoundedBodyReader::read($handle, self::MAX_RESPONSE_BYTES)` (`:415`), `MAX_RESPONSE_BYTES = 128 * 1024 * 1024` (`:48`): an oversized body is refused (`:427`), never buffered. Reached from admin-triggered guide paths on the HTTP workers: `AdminLiveTvController::refreshGuide` → `LiveTvManager::syncSdEpG()` (service built lazily via `SdEpgServiceFactory::build`, `LiveTvManager.php:1020`) and the lineup authorize/feed legs through `SdLineupHandler`. |
| Site — M3U playlist | `src/LiveTv/Tuners/Iptv/M3UParser.php::fetchOneHopViaStream()` — the hop walk `fetchViaStream()` (`:408`) dials it once per hop: `StreamUrlGuard::assertTunable()` runs BEFORE each dial (`:416`) and every `Location` target is re-jailed (`assertRedirectTarget`, `:440`). Context: `'timeout' => $timeoutSecs` (`:460`), default **10 s** from `parseUrl()` (`:241`); `follow_location = 0` + `max_redirects = 1` (`:462`/`:466`) — the walk IS the redirect policy; `ignore_errors` true, UA `Phlix/1.0 (M3U Parser)`; ssl verify on. Body read capped by `BoundedBodyReader` at `DEFAULT_MAX_BYTES = 8 * 1024 * 1024` (`:54`, cap + 1 over-read). At most `1 + MAX_REDIRECTS = 6` dials (`:61`); the 6th redirect throws (redirect budget exhausted, `:431`). Reached from `IptvTunerDriver::loadEntries()` (`:291`) at two call sites — `getStreamUrl()` (`:218`, call at `:229`) and `getChannelLineup()` (`:124`, call at `:134`, driven only from `scanChannels()` `:176`). LIVE vectors at registration: admin tune (`AdminLiveTvController.php:382` → `LiveTvManager::tuneToChannel` `:741` → `buildStreamUrl` `:808`, driver legs `:813`/`:823`/`:835`) and scheduled-recording start (`Recorder.php:1695` → `LiveTvManager::buildStreamUrlForChannel` `:859` → the same `buildStreamUrl`). The driver-level playlist import (`LiveTvManager::scanChannels` `:481` → `performIptvChannelScan` `:610` → `IptvTunerDriver::scanChannels` `:164`) exists in code but reaches NO route: `/api/v1/admin/livetv/tuners/scan` is registered **GET** (`Application.php:1623`) and its handler `scanTuners` (`AdminLiveTvController.php:135`–`:149`) performs only SSDP `LiveTvManager::discoverTuners()` (`:140`) — never this walk (the controller's `:128` docblock claiming POST is stale; the register line is disk truth); grep census: zero callers of `LiveTvManager::scanChannels` in `src/` including `start.php`/`bin/` (sole src mention, its own `:478` docblock example). Parsed playlists are cached per process for `DEFAULT_PLAYLIST_CACHE_TTL_SECS = 300` (`IptvTunerDriver.php:31`) — a cache-hit tune pays nothing. |
| Site — XMLTV guide | `src/LiveTv/Tuners/Iptv/XmlTvParser.php::fetchOneHopViaStream()` — same walk shape (`fetchBounded()` `:299`, pre-dial `assertTunable` `:308`, per-hop re-jail `:331`): `'timeout' => $timeoutSecs` (`:350`), default **30 s** from `parseUrl()` (`:264`); `follow_location = 0` + `max_redirects = 1` (`:352`/`:356`); UA `Phlix/1.0 (XMLTV Parser)`; ssl verify + SNI. Byte cap `DEFAULT_MAX_BYTES = 64 * 1024 * 1024` (`:46`); at most `1 + maxRedirects` dials, `maxRedirects` default **3** (config key `max_redirects`) — 4 dials by default. Reached from `IptvTunerDriver::scanChannels()` (`:186`, the configured `epgUrl`) — the same driver-level import path the M3U row names, and equally unwired at registration: no route reaches `LiveTvManager::scanChannels`, and the GET `tuners/scan` handler is SSDP-only, so this walk has no live HTTP-worker trigger (unlike the SD row). |
| Why it is sync | Each fetch's payload is the input to a blocking parser (SD JSON, M3U text, XML via `LIBXML_NONET`), and the whole family runs on operator actions, not the media hot path — the driver's own cache docblock: parsing "runs on operator/admin actions, not the media hot path". S-server-stream-07/08 hardened the walks (per-hop jail, hop budget, byte caps) instead of migrating them to async, and S-server-stream-10b deleted the only event-loop client the estate had for exactly this shape (the relay island). Migrating three admin-path fetch families to a coroutine HTTP client was declined as ceremony the file's header warns against; the honest remedy is this register. |
| Bound | Per-dial: `http.timeout` **10 s** (M3U), **30 s** (XMLTV), **30 s** (SD) — bounds the connect and EACH read gap, not the whole transfer: the drip caveat of Exceptions 4/5/17 applies. Unlike Exception 17's uncapped read, all three here are **hard byte-capped** (`8 MiB` / `64 MiB` / `128 MiB`), so a trickling peer's extension is finite (max bytes ÷ trickle rate), not unbounded. Per-call hop ceiling: M3U ≤ 6 dials (`MAX_REDIRECTS = 5`, enforced throw), XMLTV ≤ 1 + config (default 3), SD ≤ 3 (PHP default redirect policy). The timeout values' FIRING is measured below; the hop-budget and cap firings are pinned executable (M3U 6th-redirect-fatal test, cap +1 over-read tests). |
| Cost and blast radius | An admin guide refresh is a SYNCHRONOUS multi-leg walk — `refreshGuide` answers only after `syncSdEpG` completes, so one click stacks per-leg bounds (each ≤ 30 s × ≤ 3 dials, 128 MiB per response) on ONE HTTP worker (≈ 1/14 of HTTP capacity for that duration); every other request on that worker waits — in a coroutine the installed stream hooks make the fetch yield instead (Exception 2's behavioural probe class; outside a coroutine it freezes). A cold IPTV tune pays the playlist walk's ≤ 6 × 10 s (≤ 6 dials per hop budget), but only when the 300 s playlist cache is cold — steady-state tunes hit the cache and pay nothing; the companion ≤ 4 × 30 s XMLTV arithmetic belongs to the import walk that no route currently reaches (M3U row), so neither walk's full cold-fetch stack rides a live trigger at registration; the recording-start leg (Recorder) pays the M3U bound on the worker path, off the HTTP pool. SD's 128 MiB cap sits above legitimate multi-day program batches by construction (guard below), so healthy responses never approach the drip-extension zone. |
| Owner decision | **KEEP-vs-DELETE of the driver-level playlist import walk — DECISION NEEDED, walk KEPT (recorded 2026-12-28, S-stream-045, finding phlix-server-stream-048).** The walk the M3U and XMLTV rows above name as unwired (`LiveTvManager::scanChannels` → `performIptvChannelScan` → `IptvTunerDriver::scanChannels`) is retained on disk, not deleted: its legs were hardened by S-server-stream-07/08 (per-hop jail, hop budget, byte caps) and its tests are live (`tests/Unit/LiveTv/Tuners/Iptv/IptvTunerDriverTest.php` drives `scanChannels()` directly), so it is reserved functionality, not dead weight — but equally it is NOT a reachable admin import path. With this row the code prose says exactly that: `LiveTvManager::scanChannels()`'s `@example` — which advertised a call pattern unreachable in production — is replaced by a RESERVED/UNWIRED note citing this entry, and `performIptvChannelScan()` / `IptvTunerDriver::scanChannels()` carry the same marker. The owner's remaining call: **(1)** delete the walk (the live vectors above then shrink to the tune/record/refresh legs), or **(2)** wire a real channel-import route onto it — which would make these two fetches live HTTP-worker blocking I/O and require re-costing this entry's blast radius before shipping. Until one is picked: do not build new paths on the walk, and do not read this entry's silence as acceptance of a live trigger — it has none. This row records the decision state only; it adds no blocking call and claims no new bound. |

### Measurement (2026-12-03, birth certificate)

Each site's context is a VERBATIM copy of its options array on disk
(`/tmp/opencode/phlix-exec-1124/scratch/S-server-stream-11/harness/`), driven
over plain `http://` at a one-shot listener that accepts and answers nothing, so
the timed wait is the unanswered read (the `ssl` sections copy along but are
inert on a plain-HTTP dial; the connect completes through the listen backlog).
The probes replay each site's `@fopen($url, 'r', false, $context)` choreography
— they measure the bound firing, not the production code path:

```text
php=8.3.37 cli (dev host; swoole stream hooks not in play)
m3u    silent-peer  timeout=10  elapsed=10,010.4ms status=none body_len=0
xmltv  silent-peer  timeout=30  elapsed=30,030.3ms status=none body_len=0
sd     silent-peer  timeout=30  elapsed=30,030.3ms status=none body_len=0
m3u    refused-peer             elapsed=0.1ms      status=none body_len=0
xmltv  refused-peer             elapsed=0.2ms      status=none body_len=0
```

Each silent-peer row reproduces its site's shipped timeout (measured value =
bound plus select granularity); the refused-port controls show transport failure
returning instantly with `fopen` false — which each site already surfaces as its
own honest error arm. On production HTTP workers these calls run under the stream
hooks and yield instead of freezing; this probe says nothing about coroutine
scheduling either way. **Retake whenever the stream options change.**

| | |
|---|---|
| Regression guards | `tests/Unit/LiveTv/Tuners/Iptv/M3UParserTest.php`: `testParseUrlThrowsOversizedWhenBodyExceedsCap`, `testParseUrlAcceptsBodyExactlyAtCapAndParses`, `testFetcherReceivesTheConfiguredCap` (the 8 MiB cap); `testParseUrlRefusesNonHttpPlaylistBeforeFetching`; stream-07 hop section — `testDefaultFetchRefusesRedirectHopToDeniedCidrBeforeDiallingIt`, `testDefaultFetchRefusesRedirectHopToFileScheme`, `testDefaultFetchFollowsReJailedRelativeHopAndParses`, `testDefaultFetchRedirectBudgetExhausted` (entry + `MAX_REDIRECTS` followed hops, the 6th redirect fatal — the hop-budget bound firing in CI), `testDefaultFetchSurfacesHttpErrorStatus`. `tests/Unit/LiveTv/Tuners/Iptv/XmlTvParserMaxBytesTest.php`: `test_payload_under_limit_parses_normally`, `test_payload_over_limit_throws`, `test_transport_never_reads_past_the_configured_cap_plus_one`, `test_default_max_bytes_constant_is_64_mib` (keeps this doc's numbers pinned to code). `tests/Unit/LiveTv/Epg/SchedulesDirect/SdApiClientTest.php` F-5: `test_station_path_identity_for_canonical_sd_ids`, `test_station_path_refuses_non_bare_token`, `test_response_cap_is_above_legitimate_batch_sizes` (`MAX_RESPONSE_BYTES` 64–256 MiB band). `tests/Unit/LiveTv/Tuners/Iptv/StreamUrlGuardTest.php` guards the jail both walks dial through. No test shows the TIMEOUT values firing — the measurement above is that evidence. |


## Exception 21 — MusicBrainz plugin https lookups routed to blocking cURL (registered 2026-12-23, S-mb-001, findings phlix-musicbrainz-001/-005)

The `detain/phlix-plugin-musicbrainz` transport is venue-gated: its async
`workerman/http-client` arm is structurally dead on the production adapter
(Exception 2's TLS law), so **every** https enrichment leg — i.e. every
production leg — is one blocking `curl_exec()` inside the worker. The plugin's
docblocks cited this register as the authority for that posture; until this
entry the register carried zero musicbrainz entries, so those citations were
false to the ledger. Exception 10 (OMDb) is the shape precedent; the
difference is venue: OMDb's drain is contained to one `count = 1` scan worker,
while MusicBrainz's drain timer runs wherever `MediaItemAdded` fired — the 14
HTTP workers and the `library-scan` managed worker alike.

| | |
|---|---|
| Site | The vendored plugin `detain/phlix-plugin-musicbrainz`, `src/HttpClient.php` (not in this tree): `get()` → `selectsAsyncTransport()` falls to `getBlocking()` (one `curl_exec()`) whenever `requiresBlockingCurl()` is true — an `https://` URL **and** `Worker::$eventLoopClass === 'Workerman\Events\Swoole'`. That predicate is a string-compare mirror of `Phlix\Common\Http\EventLoopTls::requiresBlockingCurl()`; the plugin cannot import a server class, so it restates the comparison (the same mirror Exception 10 registers). Every MusicBrainz and Cover Art Archive URL is https, so under the production adapter **every** enrichment leg takes this arm; plain CLI / PHPUnit legs (venues with no loop that can drive the async arm) take it too. |
| Reached from | The plugin's enrichment drain: `onMediaItemAdded()` enqueues into the in-memory `EnrichmentQueue`, and a re-arming `Workerman\Timer` at `rate_limit_delay` (default **1100 ms**, settings floor 1000 ms / ceiling 60000 ms) releases one item per tick → `MusicBrainzApi::request()` → `HttpClient::get()`. The venue is wherever the event fired: `start.php`'s F1 block bootstraps enabled plugins into every HTTP worker's ListenerRegistry (**14** by default), and the `library-scan` managed worker (`count = 1`) dispatches `MediaItemAdded` per scanned item; the admin inline music scan dispatches it synchronously on an HTTP worker (Exception 7's seat). One enrichment is up to 4 legs at the shipped `normal` search depth (recording search, release lookup, cover-art check, artist lookup) and up to 6 at `deep`; legs are paced ≥ 1.1 s apart by the process-wide slot ledger. |
| Why it is sync | Exception 2's reason, inherited: under `Workerman\Events\Swoole` the plugin's async arm stalls after the TLS handshake and never completes, so the async arm is structurally dead in production. A bounded blocking fetch on a 1-req/s-etiquette-gated enrichment call beats a request that can never complete. |
| Bound | `CURLOPT_TIMEOUT => $this->timeout` (**15 s** — `HttpClient`'s constructor default, not settings-backed; `MusicBrainzApi` constructs `new HttpClient()` with no arguments). `CURLOPT_CONNECTTIMEOUT` is NOT set (filed separately as phlix-musicbrainz-024), so the 15 s is the whole-transfer bound, covering connect and handshake; the option set minus it hangs past 30 s (below). `CURLOPT_PROTOCOLS = HTTPS\|HTTP`, `CURLOPT_REDIR_PROTOCOLS = HTTPS`, `CURLOPT_FOLLOWLOCATION = false` — `get()` walks redirects itself and re-gates each hop (MBS-2). Pacing/backoff park: inside a coroutine the sleeper is `Swoole\Coroutine::sleep()` (cooperative); outside a coroutine a park longer than one `rate_limit_delay` is **refused** (fail-fast throw, phlix-musicbrainz-003), so the raw-`usleep` freeze outside a coroutine is ≤ 1.1 s. Backoff window: a 429/503 raises `backoffLevel` (bounded at `MAX_BACKOFF_LEVEL = 6`) and parks the next slot `min(MAX_BACKOFF_MS = **60 s**, max(delay × 2^level, Retry-After))`. |
| Cost and blast radius | Worst-case leg stall **15 s of one worker per leg**. Whether the freeze is live today depends on the hook-mask defect Exception 2 records: on the HTTP workers the curated mask (no `SWOOLE_HOOK_NATIVE_CURL`) does not reach the worker, so a leg inside a timer coroutine currently yields — a latent-defect property, not a design property, and this register states the stall: when the mask is enforced, every leg becomes a genuine ≤ 15 s freeze of ~1/14 of HTTP capacity, every connection on that worker included. On the `library-scan` worker Exception 10's posture applies (mask applied at the fork, stall real today): scan progress and `MediaItemAdded` dispatch pause for the duration. Per item at `normal` depth: up to 4 × 15 s = ≤ 60 s of stall spread over ≥ 3 × 1.1 s of pacing; `deep` adds up to 2 more legs. A 429/503 storm parks each draining process's next slot for up to the 60 s backoff ceiling — a drain-rate cost, not additional freeze. The slot ledger and backoff are per-process static, so concurrently draining workers each pay their own stall and learn their own backoff (the cross-process etiquette multiplication is filed separately as phlix-musicbrainz-002; this entry registers the stall). |
| Observability | The backoff level and window are readable on the process-state snapshot: `MusicBrainzApi::processStateForTesting()` returns `backoffLevel` and `backoffUntilHrMs` (monotonic ms) alongside the pacing slot and memo accounting, so "enrichment parked in a 429 backoff" is distinguishable from "enrichment stalled on a frozen worker" without log scraping. |

### Measurement (2026-12-23, birth certificate)

Taken on the dev host with PHP 8.3.38 CLI and libcurl 8.5.0, against the plugin
at `6739c406`. The probe called the real `HttpClient::getBlocking()` by
reflection (shipped 15 s constructor default) against a loopback TCP peer that
accepts and never answers — the register's silent-peer shape — with a verbatim
copy of the same option set run alongside to surface the curl error. The
control is that option set **minus** `CURLOPT_TIMEOUT`:

```text
A   real getBlocking, silent peer      elapsed=15003.8ms  status=NULL body=NULL
A'  option-copy harness, silent peer   elapsed=15002.7ms  errno=28
    "Operation timed out after 15002 milliseconds with 0 bytes received"
B   real getBlocking, refused peer     elapsed=0.9ms      status=NULL body=NULL
C   option set minus CURLOPT_TIMEOUT   still hanging when killed at 30 s (exit 124)
```

Row A is the load-bearing case: the shipped bound fires, 3.8 ms past 15 s
(select granularity). Row C is the conviction — with the bound removed the same
silent peer strands the transfer past 30 s, and nothing else in the set catches
it (there is no `CURLOPT_CONNECTTIMEOUT`, phlix-musicbrainz-024). Row B shows
transport failure returning instantly. The probe dials plain `http://`
loopback because `getBlocking()`'s own option set permits it — the trust fence
lives in `get()` (MBS-2) — and the production https leg shares the same
`CURLOPT_TIMEOUT` whole-transfer bound (Exception 10's shape A: handshake
complete, then silent, is bounded by exactly this option). **Retake whenever
`getBlocking()`'s option set changes.**

| | |
|---|---|
| Regression guards (plugin-side) | `tests/Unit/HttpClientAsyncWaitTest.php`: `testSwooleVenueWithHttpsSelectsBlockingCurl` (the venue gate — Swoole loop + https, the exact production shape, selects the blocking arm) with its cleartext and non-Swoole-venue counterpart arms keeping the async selection honest; `tests/Unit/HttpClientTest.php`: `testConstructorDefaultTimeout` (the 15 s constructor default named in the Bound row) plus the fixture-server legs driving `getBlocking` for real over a local `php -S`. No guard in either tree shows the bound firing — the measurement above is that evidence. |

---

## Pending owner decision — direct-play and playlist file reads on the event loop (registered 2026-11-17, UNMEASURED)

> **Status: DECISION NEEDED. This is not an accepted exception.** It is recorded
> because it is a real blocking read on the HTTP worker that no entry above covers.
> No timing has been taken for it, so no bound is claimed. Under the rule above it
> is not "accepted" until it is measured, bounded and approved by the owner.

| | |
|---|---|
| Site (a) | `vendor/workerman/workerman/src/Protocols/Http.php` `sendStream()` (≈ lines 449–490): the direct-play body loop reads `fread($handler, $size)` with `$size = 1024 * 1024` (1 MB) on the event loop. The `doWrite` loop reads one 1 MB block and sends it, and repeats while the connection's write buffer is not full; each buffer drain re-enters the loop and reads again. So a read is issued per 1 MB block while the buffer has room, not once per drain. Files under 2 MB take one blocking `file_get_contents()` instead (`encode()`, ≈ line 425). Reached through `Response::toWorkermanResponse()` → `WorkermanResponse::withFile()`, so **every `withFile()` reply shares it**: direct play (`PreRouterFastPaths::serveMediaStream()`, `GET|HEAD /media/{id}/stream`), HLS/DASH segments (`TranscodeFileServer`), artwork, avatars, book, photo and audiobook bodies. |
| Site (b) | `src/Server/Http/Controllers/TranscodeFileServer.php` `isCompletedVodPlaylist()` (added 2026-11-17, #13c): one `file_get_contents()` of at most `ENDLIST_PROBE_BYTES` = 512 bytes from the end of an `.m3u8` on each playlist request, to tell a finished VOD playlist from a live one. Same class of read, far smaller, and only for playlists. |
| Site (c) | `src/Server/Http/Controllers/TranscodeFileServer.php` `contentEtagFor()` (added 2026-11-17, item 6): for a playlist that `isCompletedVodPlaylist()` has found finished, one `file_get_contents()` of the whole playlist, capped at `PLAYLIST_DIGEST_MAX_BYTES` = 1 MiB (the read asks for cap + 1 bytes, so a file that grows is never read whole), digested with md5 for the ETag. Playlists over the cap, or unreadable, fall back to the stat-based ETag. Only finished playlists reach it, so live playlists are unaffected. Bounded by bytes, not by time, the same as site (b). |
| Reached from | Authenticated direct play and every transcode/segment request on the HTTP workers (14 by default). The relay tunnel also streams these bodies; that path was inspected and dispositioned for this entry by S-server-devices-11 (measured by inspection, 2026-12-05): the relay does NOT go through Workerman's `sendStream()`/`encode()` at all — `RelayConsumer::streamFileChunks()` hands the handle to `pumpFileStream()`, which self-pumps one `fread()` at a time capped at `min(RelayHttpResponseCodec::MAX_BODY_CHUNK, remaining)` = at most 65,534 bytes per read, parks before the next chunk while the tunnel is saturated, and keeps its egress queue under `RelayConsumer::MAX_TUNNEL_QUEUE_BYTES` (16 MiB). No timeout wraps any `fread()`, and the FILE-hook exclusion above applies identically on this path, so its time-per-read stays kernel-bounded exactly like site (a) — the owner decision below therefore EXTENDS to the relay streaming path (its per-chunk bound is simply ~16x smaller). sshfs worst case is unmeasured here (no sshfs mount on the dev host); the per-chunk byte bound is verified by inspection, not by a timing harness. |
| Why it is sync | The FILE hook is deliberately excluded from the curated Swoole mask (`src/Server/Runtime/SwooleRuntime.php`, header comment). That header records that enabling every hook (`SWOOLE_HOOK_ALL`) crashed the worker with SIGSEGV inside `swoole.so` on the production stack, and that the crashes correlated with several hooked operations, file IO via io_uring (`SWOOLE_HOOK_FILE`) among them. The FILE hook was not isolated as the cause; the mask is an allowlist that leaves it out. So a plain `fread()` is a blocking syscall on the event loop. Workerman's own `sendStream()` has no async file path, and the fix must not re-enable the hook. |
| Bound | **None enforced.** Each `fread()` is capped at 1 MB by Workerman, so each call moves at most 1 MB, but nothing caps how long the kernel takes to return that 1 MB. No timeout wraps the read. The per-chunk cap bounds the bytes, not the time. |
| Risk | **Operator-reported: the media library is on sshfs.** Not established by the repo: the only in-repo reference is the S122(b) diagnostic note in `config/scanner.php` (around line 108), which measures cold `open()` on the production vault mount. Where a library is on sshfs, a slow or stalled mount makes each `fread()` block for as long as the mount takes to answer. That freezes every connection on that worker (about 1/14 of HTTP capacity) for the duration, not only the one direct-play request. The playlist reads carry the same risk: (b) at 512 bytes, and (c) at up to 1 MiB for a finished playlist only. Duration is unmeasured; under a hung mount it is unbounded. |
| Decision needed (owner) | Pick one, and the choice needs a measurement first: **(1)** accept site (a) and (b) as bounded-per-chunk with a measured worst case on the sshfs mount, and write that into an accepted entry; **(2)** move direct-play and playlist body reads off the event loop (for example, a bounded read in a dedicated worker or process, as Exception 8 did for NAT-PMP); **(3)** keep media on local disk for the HTTP workers, or refuse direct play from network mounts. This change does not pick one, and does not touch the hook mask. |
| Measurement | **Not taken.** A birth-certificate measurement (stall time of `fread()` of a 1 MB window from the live sshfs mount under load, and of a 512-byte tail read) is the first step before any entry is accepted. |

---

## Not on this list

Everything else. In particular, do not add an entry for a call you have not
measured. Exceptions 1 and 2 were both wrong in their own source comments
before they were measured: Exception 1 claimed a bound it did not have, and
Exception 2 claimed a stall it does not cause. Exception 3 was measured before
it was written down — the numbers in its table are its birth certificate.
