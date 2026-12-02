<?php

declare(strict_types=1);

// Every connection parameter is overridable via env. Defaults match a
// stock single-host install (the install.sh-managed `phlix` MySQL user
// on localhost). CI test runs override these via phpunit.xml's <env>
// block (root / phlix_test against the GitHub Actions MySQL service).

use Phlix\Common\Env\EnvConfig;

// Boot-time DB-credential law (minors M-SERVER-38, W-min107; production
// default FLIPPED to fatal by S-server-platform-16, finding phlix-server-
// platform-037). The container path fail-closes on placeholder passwords in
// docker/docker-entrypoint.sh; systemd/bare-metal installs could previously
// boot happily with NO DB_PASSWORD env at all against an empty-cred MySQL
// user — warn-only left that door open. Now: in the production tier
// (PHLIX_ENV=production — the shipped unit's default) an UNSET *or
// explicitly-empty* DB_PASSWORD refuses the boot outright. The documented
// opt-out PHLIX_ALLOW_EMPTY_DB_PASSWORD=1 restores the historic soft posture
// (one loud boot-time E_USER_WARNING when unset; silence for the explicit
// empty string, exactly as before) for installs whose MySQL is reachable only
// over a Unix socket or an operator-managed tunnel — the same directive the
// TLS knobs (DB_SSL_*, see sslAttributes() in PhlixMySQLConnection) exist to
// make unnecessary on networked links. The older opt-in knob
// PHLIX_REQUIRE_DB_CREDENTIALS=1 stays accepted as an explicit strictness
// alias and OUTRANKS the opt-out (both set → refuse). Dev tiers and CI
// (phpunit.xml seeds DB_PASSWORD) are untouched — the silent empty default
// stays legal where it is a deliberate local choice, never a production
// surprise.
//
// Posture note (SH-024): AuthServicesProvider treats ANY environment that
// is not dev/development (and the absent case) as production-shaped by
// default, while this guard arms only on the EXACT string 'production' —
// the two files' fail-safe directions were chosen for their own blast
// radii and are deliberately NOT unified. The runtime Dockerfiles now set
// PHLIX_ENV=production in the image, so container hosts agree with the
// systemd tier on both readings. What platform-037 changed is only THIS
// guard's severity (warn → fatal-by-default with an explicit opt-out), not
// its arming condition.
//
// The $GLOBALS latch makes both effects fire ONCE per process: config files
// are cached per worker by Phlix\Config\EffectiveConfig, but direct consumers
// (BackupManager, SsdpAdvertiser) `include` this file again at runtime, and
// the warning is a boot-time statement, not a per-operation one. The latch
// key is also the documented test seam (the guard-suite resets it).
if (!isset($GLOBALS['__phlix_db_credentials_guard'])) {
    $GLOBALS['__phlix_db_credentials_guard'] = true;
    if (getenv('PHLIX_ENV') === 'production') {
        $dbPasswordEnv = getenv('DB_PASSWORD');
        if ($dbPasswordEnv === false || $dbPasswordEnv === '') {
            $requireCredentials = filter_var(
                getenv('PHLIX_REQUIRE_DB_CREDENTIALS') === false ? '0' : getenv('PHLIX_REQUIRE_DB_CREDENTIALS'),
                FILTER_VALIDATE_BOOLEAN
            );
            $allowEmpty = filter_var(
                getenv('PHLIX_ALLOW_EMPTY_DB_PASSWORD') === false ? '0' : getenv('PHLIX_ALLOW_EMPTY_DB_PASSWORD'),
                FILTER_VALIDATE_BOOLEAN
            );
            if ($requireCredentials || !$allowEmpty) {
                // Fatal by default since platform-037: missing OR explicitly-
                // empty credentials refuse the boot. The opt-out is the only
                // way back to the old soft posture, and the strict alias wins
                // over the opt-out when both are set.
                throw new RuntimeException(
                    'DB_PASSWORD is unset or empty under PHLIX_ENV=production; refusing to boot — a MySQL'
                        . ' server that accepts the empty password leaves this install with no database'
                        . ' credential at all. Set DB_PASSWORD (see README: Database & migrations);'
                        . ' PHLIX_ALLOW_EMPTY_DB_PASSWORD=1 restores the old warn-only posture solely for'
                        . ' local installs reached over a Unix socket or an operator-managed tunnel, and'
                        . ' PHLIX_REQUIRE_DB_CREDENTIALS=1 remains accepted as an explicit strictness alias'
                        . ' that outranks the opt-out.'
                );
            }
            if ($dbPasswordEnv === false) {
                // Opted-out legacy posture: the historical one-time warning,
                // unchanged in trigger condition (UNSET only — the explicit
                // empty string stays silent exactly as it was pre-flip).
                trigger_error(
                    'config/database.php: DB_PASSWORD is unset while PHLIX_ENV=production (opt-out'
                        . ' PHLIX_ALLOW_EMPTY_DB_PASSWORD is on) — the server connects with an EMPTY'
                        . ' password; if MySQL accepts it, this install has no database credential at'
                        . ' all. Set DB_PASSWORD, or turn the opt-out off to refuse such boots.',
                    E_USER_WARNING
                );
            }
        }
    }
}

return [
    'default' => 'mysql',
    'connections' => [
        'mysql' => [
            'host'      => EnvConfig::text('DB_HOST', '127.0.0.1'),
            'port'      => EnvConfig::integer('DB_PORT', 3306),
            'database'  => EnvConfig::text('DB_DATABASE', EnvConfig::text('DB_NAME', 'phlix')),
            'username'  => EnvConfig::text('DB_USER', EnvConfig::text('DB_USERNAME', 'phlix')),
            'password'  => EnvConfig::text('DB_PASSWORD', ''),
            'charset'   => 'utf8mb4',
            // Coroutine connection pool. ON by default (Track S / S9): each
            // coroutine leases its OWN connection from a bounded pool, so
            // independent queries within a worker run truly in parallel instead
            // of serialising on a single shared socket. Validated by this
            // session's concurrency audit (every in-worker cache whose coherence
            // once relied on the shared connection mutex was re-proven or fixed —
            // see TranscodeManager's epoch-stamped job-row cache) plus the S9
            // load test. The proven single-connection mutex path
            // (PhlixMySQLConnection) remains fully intact as an opt-out fallback:
            // set DB_POOL_ENABLED=0 to restore it. pool_size=1 is a safe,
            // fully-serialised middle ground. NB: `=== false` distinguishes an
            // UNSET env var (→ default '1' = on) from an explicit `DB_POOL_ENABLED=0`
            // opt-out; a plain `?: '1'` would treat the string "0" as empty and
            // silently re-enable the pool, defeating the fallback.
            'pool_enabled' => filter_var(
                getenv('DB_POOL_ENABLED') === false ? '1' : getenv('DB_POOL_ENABLED'),
                FILTER_VALIDATE_BOOLEAN
            ),
            // Per-worker pool ceiling. Each worker process keeps its OWN pool,
            // so the server-wide max is roughly (worker count × pool_size) — keep
            // it comfortably under MySQL `max_connections`. Tune via DB_POOL_SIZE.
            //
            // POOL MATH (R19-16), with the real worker counts so the arithmetic is
            // explicit rather than implied: start.php runs the HTTP fleet at
            // count = 14, and the WebSocket (:8097), hub-heartbeat, background-timer
            // and relay-tunnel workers at count = 1 each. At the shipped pool_size = 8
            // that is 14 × 8 = 112 (HTTP) plus ~4 (the count=1 workers, one pool
            // each) before scripts/migrations and any co-tenant on the same MySQL —
            // so `max_connections` must sit comfortably ABOVE ~120 just to leave the
            // default install headroom, and every +1 to DB_POOL_SIZE raises the floor
            // by another 18 connections. Do NOT size max_connections to the pool
            // alone; check `SHOW VARIABLES LIKE 'max_connections'` against the sum of
            // ALL clients of the server before lowering it.
            'pool_size' => EnvConfig::integer('DB_POOL_SIZE', 8),
            'timeout'   => 5,
            // TLS material passthrough (S-server-platform-16, finding phlix-
            // server-platform-025). The authoritative PDO-attribute builder is
            // PhlixMySQLConnection::sslAttributes(), which reads these SAME env
            // key names fresh on every connect (pool, opt-out fallback, and
            // migrations all dial through that class). This sub-array exists so
            // the config file stays the honest census of the knobs the DB layer
            // honors — mirroring how pool_* keys above carry values the pool
            // classes re-derive; nothing copies this array into the PDO
            // constructor. Empty string / null verify = knob not configured;
            // strict server-cert verification is the mysqlnd default whenever
            // TLS material is present, and only an explicit falsey
            // DB_SSL_VERIFY_SERVER_CERT relaxes it.
            'ssl' => [
                'ca' => EnvConfig::text('DB_SSL_CA', ''),
                'capath' => EnvConfig::text('DB_SSL_CAPATH', ''),
                'cert' => EnvConfig::text('DB_SSL_CERT', ''),
                'key' => EnvConfig::text('DB_SSL_KEY', ''),
                'cipher' => EnvConfig::text('DB_SSL_CIPHER', ''),
                'verify_server_cert' => getenv('DB_SSL_VERIFY_SERVER_CERT') === false
                    ? null
                    : filter_var(getenv('DB_SSL_VERIFY_SERVER_CERT'), FILTER_VALIDATE_BOOLEAN),
            ],
        ],
    ],
];
