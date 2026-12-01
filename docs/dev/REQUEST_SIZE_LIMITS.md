# Request size limits

**Status: PINNED (S-http-28).** This page names every inbound request-size ceiling the
resident server enforces, the constant that owns it, and the exact over-limit behavior.
It exists because before S-http-28 the production HTTP ceiling was a number no file in
this repo named — Workerman's inherited default — so a vendor upgrade could move it
silently. Everything below is pinned by
`tests/Unit/Server/Workerman/HttpRequestSizeCeilingGuardTest.php`.

## The rails

| Rail | Limit | Owner | Over-limit behavior |
|---|---|---|---|
| HTTP `:8096` | **10485760 bytes (10 MiB)** per connection package | `\Phlix\Server\Runtime\ListenEndpoints::DEFAULT_HTTP_MAX_PACKAGE_SIZE`, assigned per accepted connection by the HTTP worker's `onConnect` in `start.php` | `Content-Length` over the ceiling → `413` reply, connection closed by the protocol layer; chunked bodies are capped at the same number |
| WebSocket `:8097` | inherited vendor default | Workerman `TcpConnection::$defaultMaxPackageSize` — deliberately NOT re-pinned here (see below) | oversized frames close the connection (the vendor applies `maxPackageSize` to WS frame accumulation, not HTTP packages; the WS handshake header block has its own vendor-internal limit) |

## HTTP (`:8096`) — the one we own

The value is `10485760` bytes (10 MiB). It applies to the whole HTTP package (header
block plus body) buffered per connection before `HttpHandler` ever sees a request, and
it fails closed: the vendor `Http` protocol answers `413 Content Too Large` and closes
the connection before dispatch, so an oversized request never reaches routing,
authentication, or any storage code.

The number EQUALS the vendor default it replaced — S-http-28 moved ownership, not
behavior. `start.php` sets it explicitly in the HTTP worker's `onConnect` (assigned
pre-fork, running per connection before any request byte is parsed), so the ceiling is
now a deliberate, named, pinned choice instead of an accident of the vendor's default.
The guard test mirror-pins our constant against `TcpConnection::$defaultMaxPackageSize`
as a tripwire: if a future Workerman upgrade moves the vendor default, that test reddens
and forces a conscious keep-or-follow decision.

## WebSocket (`:8097`) — stays inherited, on record

This rail deliberately keeps the inherited vendor default. SyncPlay traffic is
frame-sized (the vendor gates frame accumulation with the same property) and the
handshake header block is bounded by a separate vendor-internal limit; S-http-28 scoped
the explicit pin to the HTTP listener only. If the WS rail ever needs its own ceiling,
give it a named constant here the same way, and update the guard test's
`test_the_websocket_rail_stays_inherited_by_decision` with the reason.

## Not an inbound limit, listed to stop confusion

- The plugin installer caps downloaded packages at 64 MiB
  (`HttpInstaller::MAX_PACKAGE_BYTES`, private to that class). That is an outbound fetch
  limit, not a request-size ceiling.
- `php.ini`'s `upload_max_filesize` / `post_max_size` do NOT apply to these listeners —
  the resident server parses requests in the vendor protocol layer, not PHP-CGI/FPM.
  The 10 MiB package ceiling above is what a request actually meets.

## Change ritual

To move the HTTP ceiling: edit `ListenEndpoints::DEFAULT_HTTP_MAX_PACKAGE_SIZE`, update
this page's numbers in the same commit, and rotate the guard test's
`EXPECTED_CEILING_BYTES`. A commit that changes one of the three without the others
goes red by design.
