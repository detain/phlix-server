<?php

use Phlix\Common\Env\EnvConfig;

// R14-06 (SRV-OPS, 2026-10-14): server.host/port, websocket.host/port,
// worker.count and process.reloadable/reuse_port are now HONORED by
// start.php through \Phlix\Server\Runtime\ListenEndpoints (env > config >
// default). Env seams: PHLIX_HTTP_HOST / PHLIX_HTTP_PORT /
// PHLIX_HTTP_WORKER_COUNT / PHLIX_WS_HOST / PHLIX_WS_PORT — the env wins
// over the values below, empty string counts as unset. The resolved
// host/port are written back into this array before the fork, so the DLNA
// advertisement and the WebSocketServer status metadata describe the
// socket that actually binds.
return [
    'server' => [
        'name' => 'Phlix Media Server',
        // HTTP listener bind host (start.php §3). Use '[::]' (bracketed)
        // for IPv6 any, '127.0.0.1' to serve loopback only.
        'host' => '0.0.0.0',
        // HTTP listener bind port (start.php §3). The DLNA/CDS advertised
        // port reads this same value, so changing it moves both.
        'port' => 8096,
        'context' => [],
    ],
    'worker' => [
        // HTTP worker pool size (start.php §3). 'auto' resolves to the
        // shipped pool of 14, shrunk to the container's cgroup CPU quota
        // when one is visible — a k8s `cpu: 2000m` limit yields 2 workers,
        // not 14 (SH-025; Workerman has no auto-scaling pool, the size is
        // fixed at boot, and 14 was the number every real deploy ran with
        // before this key existed). With no detectable limit 'auto' still
        // means exactly 14. A positive int sets it explicitly; the env
        // seam PHLIX_HTTP_WORKER_COUNT wins over this key. The WebSocket
        // worker's count is NOT configurable (count=1 law: one
        // authoritative SyncPlayManager).
        'count' => 'auto',
        // NOTE (R14-06): deliberately NO 'stdout_file' key here. Workerman's
        // stdout capture (Worker::$stdoutFile) stays unset — the systemd unit
        // routes raw process stdout to the journal (`StandardOutput=journal`)
        // and the container captures it likewise; redirecting it into a repo
        // file would mute both. Application-level logs go through Monolog —
        // see PHLIX_LOG_STDOUT / PHLIX_LOG_LEVEL in the README env table.
        // Master PID file (start.php → PidFile::apply(); the admin restart
        // endpoint reads the same file via PidFile::effectivePath()). Env seam
        // PHLIX_PID_FILE wins, empty string counts as unset (SRV-S17). If the
        // directory cannot be created/written, boot keeps going on Workerman's
        // default (<repo>/workerman.start.php.pid), logs that path, and the
        // restart endpoint follows it there.
        'pid_file' => EnvConfig::text('PHLIX_PID_FILE', '/var/run/phlix/pid'),
    ],
    'process' => [
        // → Worker::$reloadable on both listening workers (start.php §3/§4a).
        // SIGUSR2 graceful reload re-forks children from the running master.
        'reloadable' => true,
        // → Worker::$reusePort on both listening workers (start.php §3/§4a).
        // Ships FALSE on purpose: the key used to be inert while Workerman's
        // own default (false) ran, and wiring it at `true` would have
        // silently switched every deploy to SO_REUSEPORT (per-worker
        // sockets; Workerman documents reload degrading to restart under
        // it). Opt in knowingly: set true only when a kernel-level listen
        // distribution across the pool is what you want.
        'reuse_port' => false,
    ],

    // Swoole coroutine runtime (consumed by start.php via
    // src/Server/Runtime/SwooleRuntime.php). The HTTP worker runs under Swoole's
    // event loop with a CURATED hook ALLOWLIST: SWOOLE_HOOK_ALL crashed the
    // worker with general-protection faults inside swoole.so (exit status 139)
    // on PHP 8.5 / Swoole 6.2.1 / kernel-7 io_uring. Only socket/sleep/stream
    // hooks (needed by the coroutine MySQL pool + network IO) are enabled;
    // file/proc/curl/stdio AND the exec/shell_exec blocking-function hook (the
    // ffmpeg-spawn crash trigger) run as plain blocking syscalls.
    'coroutine' => [
        // Set false to disable the coroutine runtime hook entirely while keeping
        // Swoole as the event loop — the most conservative option.
        'enabled' => true,
        // Override the curated default with an explicit SWOOLE_HOOK_* bitmask if
        // you need to re-enable a specific hook, e.g.
        //   'hook_flags' => SWOOLE_HOOK_ALL & ~SWOOLE_HOOK_FILE,
        // Leave unset to use SwooleRuntime::safeHookFlags().
        // 'hook_flags' => null,
    ],

    // FFmpeg / transcoding settings (binary paths, hardware accel, timeouts).
    // Loaded here so the DI providers (MediaServicesProvider, the transcode
    // wiring) see it via $appConfig['ffmpeg'] in the sole live entry point
    // (the Workerman daemon Application boot; S171 deleted the
    // public/index.php CGI path),
    // rather than only the ad-hoc include bin/phlix does for hwaccel probing.
    'ffmpeg' => require __DIR__ . '/ffmpeg.php',

    // Hub subsystem config (enrollment, heartbeat, the public URL the server
    // advertises during pairing). Sourced from config/hub.php so the DI layer
    // (HubServicesProvider reads $config['hub']) gets the real key_path /
    // config_dir / public_url instead of its bare defaults — previously this
    // file was never loaded, so the server advertised no hostname candidates.
    'hub' => require __DIR__ . '/hub.php',
    'relay' => require __DIR__ . '/relay.php',

    // Live TV / DVR settings (tuners, storage_path, comskip, dvr padding).
    // Loaded here so the DI layer (LiveTvServicesProvider reads
    // $appConfig['livetv']) wires the fully-assembled DVR stack — Recorder +
    // LiveTvManager + RecordingScheduler — with the real storage_path,
    // max_storage_bytes and comskip settings in the sole live entry point
    // (the Workerman daemon in start.php; S171 deleted the
    // public/index.php CGI path),
    // instead of the bare per-class constructor defaults. Without this the
    // capture pipeline had no wired producer at all. (SV-3.1b0)
    'livetv' => require __DIR__ . '/livetv.php',

    // Theme-music (M3) producer config. Sourced here so MediaServicesProvider
    // (which reads $config['theme_music']) builds the ThemeMusicConfig with the
    // real enabled/source/cache_dir instead of bare defaults.
    'theme_music' => require __DIR__ . '/theme_music.php',

    // Newsletter config. Sourced here because Application::startNewsletterTimerIfEnabled()
    // reads $config['newsletter'] — without this line that array was permanently
    // absent, the `enabled` gate returned early on every boot, and the weekly
    // newsletter could never send regardless of configuration. Composing it also
    // makes the `newsletter.*` admin settings genuinely reachable via
    // EffectiveConfig::overlayAppConfig(), which refuses to create absent keys.
    // Ships disabled: config/newsletter.php sets 'enabled' => false.
    'newsletter' => require __DIR__ . '/newsletter.php',

    // Local artwork cache (SV-3.4) config. Sourced here so MediaServicesProvider
    // constructs ArtworkStorage with the operator-configured `storage_path`
    // (env ARTWORK_STORAGE_PATH) instead of the hard-coded /var/artwork default.
    // Reaches the sole live entry point (the Workerman daemon in start.php;
    // S171 deleted the public/index.php CGI path), exactly like the
    // ffmpeg/hub/relay/theme_music sub-arrays.
    'artwork' => require __DIR__ . '/artwork.php',

    // Metrics / live-traffic telemetry config (Step S1). Sourced here so
    // MetricsServicesProvider (which reads $config['metrics']) constructs the
    // registry/collector/flush-service/repository with the real
    // enabled/bucket/retention knobs instead of bare defaults. Reaches the sole live entry point
    // (the Workerman daemon in start.php; S171 deleted the public/index.php
    // CGI path), exactly like the ffmpeg/hub/relay/theme_music sub-arrays.
    'metrics' => require __DIR__ . '/metrics.php',

    // Folder-watch config. Sourced here so MediaServicesProvider (which reads
    // $config['folder_watch']) builds FolderWatchScheduler with the real
    // enabled/interval knobs instead of its constructor defaults. Reaches the sole live entry point
    // (the Workerman daemon in start.php; S171 deleted the public/index.php
    // CGI path), exactly like the ffmpeg/hub/relay/theme_music sub-arrays.
    // Ships disabled: config/folder_watch.php sets 'enabled' => false.
    'folder_watch' => require __DIR__ . '/folder_watch.php',

    // HLS streaming settings. `segment_dir` is the SINGLE source of truth for
    // where transcoded HLS variants (stream_0.m3u8 + segment_0_NNN.ts) live: the
    // TranscodeManager writes there and HlsController/HlsStreamer read from the
    // very same directory. It defaults to a writable temp path so on-demand
    // transcoding works out of the box without provisioning /var/segments.
    // Env override: PHLIX_SEGMENT_DIR — under systemd's PrivateTmp the temp
    // default is a per-start scratch namespace, so every deploy/restart wipes
    // the cache and each cold first-play re-pays 3–6.6 s of inline transcode
    // (FIELD-hub-phlix). Deployers point this at a persistent, writable path
    // (install.sh provisions /var/phlix/hls) to keep the cache across
    // restarts; the 8 GiB / 3 h budget governs it identically. An unusable
    // value (relative, non-writable, uncreatable) aborts boot in start.php
    // with a clear message — never a silent fallback (SegmentCacheDirectory).
    // `base_url` is only used to build absolute playlist URLs for casting.
    'hls' => [
        'segment_dir' => EnvConfig::text('PHLIX_SEGMENT_DIR', sys_get_temp_dir() . '/phlix_hls'),
        'base_url' => 'http://localhost:8096',
        // Target HLS segment duration (seconds). 6s is the Apple-recommended
        // default and keeps the segment count (and per-request overhead) sane.
        'segment_seconds' => 6,
        // C6 (playback-lag): head-start window — the number of top-rung
        // segments a freshly created HLS job pre-generates in the background
        // (via the same on-demand producer, launch-only) instead of letting
        // the first reader build each one inline at 3–6.6s on a cache-cold
        // boot (FIELD-hub-phlix). 0 disables the head start; the read-time
        // producer is untouched either way, so this only controls whether the
        // first window is already encoding when the playlist lands. Env
        // override: PHLIX_SEGMENT_PREWARM_SEGMENTS.
        'prewarm_segments' => EnvConfig::integer('PHLIX_SEGMENT_PREWARM_SEGMENTS', 3),
        // Ceiling on simultaneous on-demand segment encodes across all jobs. Each
        // segment is a full decode+encode; unbounded concurrency (many viewers, or
        // one viewer's timed-out retries) saturates the CPU so every encode slows
        // past the client's fragment timeout and playback fails. Requests over the
        // ceiling get a fast 503 + Retry-After so the client backs off. Tune toward
        // the box's core count. Env override: HLS_MAX_CONCURRENT_SEGMENTS.
        'max_concurrent_segments' => EnvConfig::integer('HLS_MAX_CONCURRENT_SEGMENTS', 8),
        // Size budget (bytes) for the on-demand segment cache. `segment_dir` is
        // often a RAM-backed tmpfs, and on-demand jobs never self-clean, so without
        // a ceiling the cache grows until the filesystem fills and encodes fail with
        // ENOSPC. Over budget, least-recently-used sessions are evicted. Default 8 GiB.
        'cache_max_bytes' => EnvConfig::integer('HLS_CACHE_MAX_BYTES', 8 * 1024 * 1024 * 1024),
        // Age (seconds) after which an idle segment session is reclaimed regardless
        // of the size budget — an abandoned watch. Default 3 hours.
        'cache_max_age' => EnvConfig::integer('HLS_CACHE_MAX_AGE', 10800),
        // SV-1.9: minimum free bytes required on the segment-cache filesystem before
        // an on-demand encode is attempted. `segment_dir` is often a small RAM-backed
        // tmpfs; when free space falls below this floor the encode is rejected with a
        // fast 503 + Retry-After (via HlsController) and an opportunistic sweep is
        // triggered, rather than letting FFmpeg hit ENOSPC and cascade into silent
        // 404s at the player. Sibling of cache_max_bytes/cache_max_age; the
        // TranscodeManager applies the same 500 MiB default when this key is absent.
        // Env override: HLS_MIN_DISK_SPACE_BYTES (mirrors the config key, like
        // cache_max_bytes↔HLS_CACHE_MAX_BYTES and max_concurrent_segments↔
        // HLS_MAX_CONCURRENT_SEGMENTS).
        'min_disk_space_bytes' => EnvConfig::integer('HLS_MIN_DISK_SPACE_BYTES', 500 * 1024 * 1024),
    ],

    // WebSocket server settings for SyncPlay realtime communication.
    // The WS worker runs as count=1 (one authoritative SyncPlayManager for all
    // connections) on a dedicated port separate from the HTTP workers.
    'websocket' => [
        // SyncPlay WS bind host/port (start.php §4a) — honored since
        // R14-06; env seams PHLIX_WS_HOST / PHLIX_WS_PORT win. start.php
        // overwrites these two keys with the RESOLVED values before forking,
        // so what WebSocketServer reports in status always matches the bind.
        'host' => '0.0.0.0',
        'port' => 8097,
        // Interval for cleaning up stale connections (seconds).
        'stale_connection_timeout' => 300,
        // Interval for cleaning up stale SyncPlay groups (seconds).
        'stale_group_timeout' => 3600,
        // SV-4.7: HMAC secret used to validate the JWT presented in the WS
        // handshake query string (?token=). Sourced from the SAME JWT_SECRET the
        // HTTP auth layer (AuthServicesProvider / JwtHandler) uses, so a token
        // minted at login validates here too. When set, WS auth is ENFORCED:
        // token-less/invalid handshakes are rejected. When empty (JWT_SECRET
        // unset — a bare dev box), connections are allowed anonymously. In
        // production JWT_SECRET is always present (the boot guard refuses to
        // start otherwise), so WS auth is enforced there.
        'jwt_secret' => EnvConfig::text('JWT_SECRET', ''),
        // CP-007/CP-024 (COOKIE-DESIGN.md §4.1) + the 2026-11-10
        // admin-control wiring: the legacy `?token=` WS carrier is on a
        // three-phase retirement — PHASE A shipped the behavior plus a
        // redacted per-handshake telemetry line (that census timed PHASE B);
        // PHASE B defaulted the shipped posture to DENY once the last query
        // producer (mobile, §4.4) flipped; PHASE C removes the branch one
        // release later. This line contributes ONLY the ENV tier of the gate:
        // a set-and-non-empty PHLIX_WS_QUERY_TOKEN=allow|deny is the operator
        // override in BOTH directions (an explicit 'allow' restores PHASE A
        // byte-ident — the straggler escape hatch; an explicit 'deny'
        // outranks an admin-row allow). Unset/empty passes through as null —
        // operator SILENCE, not a synthesized deny — and the admin row
        // auth.ws_query_token (shared schema, read live per handshake) then
        // decides; with no row the gate denies, the same shipped default CP-024
        // lands today, resolved in ONE place: \Phlix\Server\WebSocket\
        // QueryTokenGatePolicy. The explicit-value parse rule is UNMOVED from
        // PHASE A (among SET env values only an exact 'deny' denies;
        // unrecognized values still behave 'allow', the SH-064 TLS-gate
        // family's never-lock-out rule — what CP-024 flipped is the shipped
        // default, not the vocabulary). Env is restart-class like host/port;
        // the admin row is live without restart. The gate governs the QUERY
        // carrier only; bearer and admitted-cookie legs are unaffected under
        // every setting (CP-006 precedence law, §2.3).
        'query_token' => EnvConfig::nullableText('PHLIX_WS_QUERY_TOKEN'),
    ],

    // S445 write-through publish bridge: private unix socket the 14 HTTP
    // workers write one NDJSON mutation frame per REST create/join/leave
    // (AFTER durably persisting to syncplay_snapshots) and the single WS
    // worker (:8097, count=1) listens on, applying frames to its live
    // SyncPlayManager so REST-mutated rooms are visible to WebSocket
    // clients without a restart. The WS worker never becomes a DB reader.
    // Not a network service: no host/port, no public exposure - access is
    // the socket file's 0600 mode (the supervisor topology forks all
    // workers from one master, one user). Publish is bounded (default
    // 250 ms) and fire-and-forget; a failed publish is logged, never
    // degrades the REST response, and self-heals on the group's next
    // mutation. Full model + loss posture: docs/dev/SYNCPLAY_WRITE_THROUGH_BRIDGE.md
    'syncplay_bridge' => [
        // SYNCPLAY_BRIDGE=0 disables both ends (HTTP publishes nothing, WS
        // listens nowhere) - rail then stays persist-only.
        'enabled' => getenv('SYNCPLAY_BRIDGE') !== '0',
        // SYNCPLAY_BRIDGE_SOCKET overrides the bind path (multi-instance boxes).
        'socket_path' => EnvConfig::text('SYNCPLAY_BRIDGE_SOCKET', dirname(__DIR__) . '/var/syncplay-bridge.sock'),
        // MED-1(1): the bridge's per-boot shared secret. Optional. start.php
        // pins it pre-fork (config value -> env -> random) so all forked
        // workers inherit one secret without it ever hitting disk; an explicit
        // value is REQUIRED only for split topologies (separate masters
        // reaching one socket). Mismatched tokens fail CLOSED (frames dropped).
        'token' => EnvConfig::nullableText('PHLIX_SYNCPLAY_BRIDGE_TOKEN'),
        // Hard budget for one frame's connect+full-write in an HTTP worker.
        'publish_timeout_ms' => EnvConfig::integer('SYNCPLAY_BRIDGE_TIMEOUT_MS', 250),
    ],

    // SV-4.15: per-surface rate limiting for the server's previously-UNLIMITED
    // auth surfaces (register / refresh / WebAuthn start+finish / public JWKS /
    // :8097 WS-connect). Each surface named in
    // Phlix\Common\RateLimit\RateLimitProfiles gets its OWN limiter instance
    // (registered in AuthServicesProvider) with its own {max, window}; a single
    // shared budget across unrelated surfaces would be wrong. `login` is
    // DELIBERATELY absent — it keeps its own IP-keyed DB-backed
    // DbLoginRateLimitStore (migration 074), untouched by this framework.
    //
    // Backend per surface (AuthServicesProvider decides via
    // RateLimitProfiles::isDbBacked()):
    //   register / refresh / webauthn_start / webauthn_finish -> shared
    //     DB-backed DbRateLimiter (migration 085) so the brute-force budget is
    //     TRUE-global across all HTTP workers (an in-memory limiter would give
    //     ~max × workers on these credential-enumeration surfaces);
    //   jwks / ws_connect -> worker-local in-memory RateLimiter (jwks is a
    //     public, cache-frontable DoS surface; the :8097 WS worker runs count=1
    //     so per-worker == global there anyway).
    //
    // Each surface's max/window is env-overridable via bare
    // RATE_LIMIT_<SURFACE>_MAX / RATE_LIMIT_<SURFACE>_WINDOW (server convention,
    // mirroring the hls block's HLS_* knobs); absent env vars fall back to
    // RateLimitProfiles::defaults().
    'rate_limit' => (static function (): array {
        $limits = [];
        foreach (\Phlix\Common\RateLimit\RateLimitProfiles::defaults() as $spec) {
            $envPrefix = 'RATE_LIMIT_' . strtoupper($spec['key']);
            $limits[$spec['key']] = [
                'max'    => EnvConfig::integer($envPrefix . '_MAX', (int) $spec['max']),
                'window' => EnvConfig::integer($envPrefix . '_WINDOW', (int) $spec['window']),
            ];
        }
        return $limits;
    })(),

    // SV-4.15 (HIGH fix): trusted-proxy set used to derive the REAL client IP for
    // rate-limit keys from X-Forwarded-For / X-Real-IP. The shipped nginx +
    // HAProxy front Phlix over loopback (nginx -> 127.0.0.1:8096, HAProxy ->
    // 127.0.0.1:8097) and APPEND the connecting address to XFF, so the DEFAULT
    // trusted set is LOOPBACK ONLY: TrustedProxyResolver then walks XFF
    // right-to-left past the loopback hop and returns the first untrusted entry
    // (the real client the edge proxy observed), ignoring any client-forged
    // leftmost value. Override with a comma-separated IP/CIDR list via the bare
    // TRUSTED_PROXIES env when a NON-loopback proxy fronts the server. Do NOT add
    // RFC1918 for this loopback-proxy deployment: it would make a LAN client's own
    // address be skipped as a "proxy" and re-expose the forged hop. This key is
    // introspection/documentation only — the resolver reads the env itself.
    'trusted_proxies' => \Phlix\Common\Http\TrustedProxyResolver::configuredProxies(),
];
