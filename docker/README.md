# Phlix Server Docker Images

This directory contains the three Dockerfile variants Phlix ships:

| Variant | Base image | Purpose | PHP path layout |
|---|---|---|---|
| `Dockerfile` | `ghcr.io/detain/phlix-base` (`php:8.3-cli-alpine`) | Default, software transcoding only | `/usr/local/etc/php/conf.d/zz-phlix.ini` (Alpine canonical) |
| `Dockerfile.nvidia` | `nvidia/cuda:12.9.2-runtime-ubuntu24.04` | NVIDIA NVENC/NVDEC HW accel | `/etc/php/8.3/cli/conf.d/99-phlix.ini` + symlink to Alpine path |
| `Dockerfile.intel` | `ubuntu:24.04` | Intel QuickSync / VAAPI HW accel | `/etc/php/8.3/cli/conf.d/99-phlix.ini` + symlink to Alpine path |

> The shared base was `php:8.3-fpm-alpine` + `apk add nginx` until S163. A
> `-fpm` base carries the `php-fpm` binary **and** `EXPOSE 9000` whatever the
> package list says, so the Alpine image kept shipping both while three unit
> tests asserted it shipped neither — they simply did not scan
> `Dockerfile.base`. It is now `php:8.3-cli-alpine`, nginx is gone, and
> `allDockerfileProvider()` in `tests/Unit/Docker/DockerEntrypointTest.php`
> covers every `docker/Dockerfile*` in the repo, with a test that fails if a
> new one is added outside the net.

All three land on **PHP 8.3**, matching CI. Production runs **8.5** — that gap
is deliberate and recorded, not accidental; no gate currently runs the engine
production runs.

## Serving model — the Workerman daemon, and nothing else

A container runs exactly one program: `php /var/www/html/start.php start`, under
supervisord. **There is no nginx and no php-fpm in the image.** That mirrors
production, where `scripts/install.sh` fronts `127.0.0.1:${HTTP_PORT}` for
REST/SPA traffic; the SyncPlay WebSocket is a SEPARATE plaintext listener on
`:8097` (the HTTP worker has zero upgrade logic — WS does not share the HTTP
port), and `deploy/haproxy.cfg` shows one way to front that second listener.
Workerman serves the `/app` SPA shell and all static assets itself
(`HttpHandler::serveStatic()`). TLS and host routing belong to whatever fronts
the container.

Ports — what `start.php` binds by default:

| Port | Worker | Traffic |
|---|---|---|
| `8096` | `phlix-server-http` (count 14) | REST, the `/app` SPA, static assets, `/health`. No WebSocket upgrades here. **This is the HTTP port to front.** |
| `8097` | `phlix-server-ws` (count 1) | The SyncPlay WebSocket worker — its own TCP route, long timeouts, no path routing (plain HTTP GET answers 400, which means ALIVE). |

Nothing listens on 80 or 443. If you are migrating from an older compose file,
change `"<host>:80"` to `"<host>:8096"`.

### Migration failures: strict by default

Since R14-12 all three runtime images ship `ENV PHLIX_MIGRATIONS_STRICT=1`: if
`scripts/run-migrations.php` fails — or cannot run at all (no DB configured) —
the entrypoint prints the `PHLIX-MIGRATION-FAILURE` /
`PHLIX-MIGRATIONS-NOT-RUN` banner and **exits instead of starting**, so a
half-migrated schema never serves traffic unnoticed. This inverts only the
IMAGE default, not the script's: the entrypoint's own fallback when the flag
is unset remains boot-anyway-with-banner. Dev opt-out: run with
`-e PHLIX_MIGRATIONS_STRICT=0` (the repo-root development `docker-compose.yml`
does exactly that). Compose examples and the Kubernetes charts keep strict on.

### Logs, queues and the production tier: the SH-024 durability posture

Since SH-024 all three runtime images ship two more defaults:

- `ENV PHLIX_LOG_STDOUT=1` — the Monolog `stdout` sink is ON by default, so
  app records reach `docker logs` / `kubectl logs`. Before this, the file
  handlers in `config/logger.php` wrote `.logs/` **inside the image layer**
  (repo-relative paths — ephemeral), and the `phlix_logs:/var/phlix/logs`
  mount carried only supervisord's own captures (`phlix.log`,
  `phlix-error.log`); an operator tailing `docker logs` saw no application
  records at all. The file handlers still work; stdout ADDS a sink. Opt out
  with `-e PHLIX_LOG_STDOUT=0`.
- `ENV PHLIX_ENV=production` — arms the boot-time DB-credential law in
  `config/database.php` (warning by default, hard refusal with
  `PHLIX_REQUIRE_DB_CREDENTIALS=1`), matching the systemd unit's default
  tier. The entrypoint maps `PHLIX_DATABASE_*` to `DB_*`, so the shipped
  examples stay silent; only a truly unset password raises the warning.

The compose examples additionally set `PHLIX_JOB_QUEUE_ROOT=/var/phlix/data/jobs`
so transcode/metadata job queues land on the `phlix_data` volume instead of the
ephemeral repo-relative `var/jobs`, and the server-only example's healthcheck
carries `start_period: 90s` — a compose `healthcheck` block REPLACES the image
`HEALTHCHECK` wholesale, silently dropping the Dockerfile's start period.

Since S-server-once-28 every shipped compose file (the root `docker-compose.yml`
and all three examples) also sets `PHLIX_SEGMENT_DIR=/var/phlix/data/hls`, so the
HLS segment cache rides the same `phlix_data` volume instead of the container's
temp dir — the docker analogue of the systemd unit's `PrivateTmp` lesson: a cache
that dies with the container makes cold first-plays re-pay 3–6.6 s of inline
transcoding, and the root compose now carries `PHLIX_JOB_QUEUE_ROOT` too. The
Helm chart arms both variables on the data PVC with the same values
(`config.segment_dir` / `config.job_queue_root` override only if the volume moves).

### Debugging and audit-log handling (ops notes)

- Xdebug is not installed in the published images; there is nothing to
  disable in production. Debug tooling belongs in a local dev build only.
- `.logs/` PII and retention: `.logs/app.log`, `error.log` and the audit
  log can contain usernames, IP addresses, user agents and media paths
  (personal data). Keep the directory readable only by the service user,
  exclude it from public backups/support bundles unless scrubbed, rotate it
  (logrotate or the example compose files' `logging` caps for stdout), and delete per
  your retention policy. Treat audit entries as personal data for GDPR-style
  access/erasure requests.

### Verifying an image actually runs

`docker build` never executes `CMD`, `ENTRYPOINT` or `HEALTHCHECK`, so a green
build proves nothing about the runtime path — for the whole life of these images
supervisord started the then-present one-shot CGI front controller
(`public/index.php`, since removed by S171) instead of `start.php`, and no
container had ever served a request. Boot it:

```bash
scripts/docker-boot-smoke.sh docker/Dockerfile        phlix-boot:alpine
scripts/docker-boot-smoke.sh docker/Dockerfile.intel  phlix-boot:intel
scripts/docker-boot-smoke.sh docker/Dockerfile.nvidia phlix-boot:nvidia
```

That script builds the image (rebuilding the shared base first, because the
pipeline is two-stage), runs it against a throwaway MySQL on a private network,
and makes 20 assertions (the authoritative per-check list is `EXPECTED_CHECKS`
in `scripts/docker-boot-smoke.sh` — the prose below narrates it): `/health` 200s; the migration step reported success;
the schema really is there when reached with the application's own credentials;
every supervisord program is `RUNNING`; the application, its Workerman workers
AND the `exit-on-fatal` event listener hold their pids across a 90 s window
(the listener is the only thing that turns a FATAL into a dead container, so a
listener that crash-loops is its own failure); `start.php` is the running
process and no CGI/FPM/nginx process is; `:8097` answers both inside the
container and through the published port mapping; the SPA shell and its
immutable assets are served; the container reaches `healthy` and its
HEALTHCHECK start period is short enough for `unhealthy` to be reachable;
`composer check-platform-reqs` is clean; and — destructively, last — a program
driven into FATAL kills the container with a **non-zero** exit code.

It then checks **itself**: every assertion is registered by name and a check
that produced no verdict fails the run. That guard exists because a check that
silently never executed once let this gate print `ALL ASSERTIONS PASSED`
against a broken image.

CI runs the same script in the `docker-boot-gate` job.

### Configuration the container needs

`docker/docker-entrypoint.sh` maps the names every documented deployment sets
onto the names the application actually reads:

| You set | The app reads |
|---|---|
| `PHLIX_DATABASE_HOST/PORT/NAME/USER/PASSWORD` | `DB_HOST` / `DB_PORT` / `DB_DATABASE` / `DB_USER` / `DB_PASSWORD` |
| `PHLIX_SECRET_KEY` | `JWT_SECRET` |

`start.php` refuses to boot without a JWT signing key. If neither `JWT_SECRET`
nor `PHLIX_SECRET_KEY` is set, the entrypoint generates one and persists it to
`/var/phlix/config/jwt_secret` so it survives restarts — **mount
`/var/phlix/config`**, or every restart invalidates all sessions and signed
media URLs (the entrypoint says so loudly if it cannot write the file).

### What the container's exit code means, and which `restart:` policy to use

The container's PID 1 is `docker/docker-entrypoint.sh`, not supervisord.
supervisord runs as its child so the entrypoint can translate a supervised
program's collapse into an exit code an orchestrator can act on:

| exit code | meaning |
|---|---|
| `0` | clean shutdown — `docker stop`, SIGTERM/SIGINT/SIGQUIT, or supervisord exiting normally |
| **`70`** | **a supervised program entered FATAL.** The application is not running and supervisord has stopped retrying it. `docker logs` carries the `PHLIX-SUPERVISOR-FATAL` and `PHLIX-SUPERVISOR-FATAL-EXIT` banners; the cause is in `/var/phlix/logs/phlix-error.log`. |
| anything else | supervisord's own exit status, passed through unchanged |

70 is `EX_SOFTWARE` from `sysexits.h`. It exists because a FATAL used to leave
the container sitting `Up` with nothing serving — the exact shape of the outage
these images were fixed for — and because signalling supervisord makes it exit
**0**, which `restart: on-failure`, k8s `restartPolicy: OnFailure`,
`docker wait` and every exit-code alert read as success.

**This changes what a FATAL does to a running deployment.** Every compose file
here uses `restart: unless-stopped`, which restarts the container on *any*
exit, so a persistent FATAL becomes a container-level restart loop that re-runs
the whole migration chain on every cycle. That is still better than a silent
`Up`, but pick deliberately:

| policy | behaviour on exit 70 |
|---|---|
| `unless-stopped` (shipped) | restarts forever; survives a daemon restart. Fine when the cause is transient (a database that comes up late). |
| `on-failure:5` | restarts at most five times, then leaves the container `Exited (70)` where monitoring and `docker ps -a` can see it. Use this if you alert on exit codes. |
| `no` | leaves it dead on the first FATAL. |

The HEALTHCHECK is the other half: the container goes `unhealthy` within
`90 s + 3 × 30 s` if `/health` stops answering, which is what a k8s
`livenessProbe` consumes. Neither signal is consumed by compose on its own —
`unless-stopped` does not react to `unhealthy`.

## Base image (shared)

The slow part of the default Alpine build is compiling **Swoole** and **php-uv**
from source. That work — plus the OS packages, PHP, and Composer — now lives in
a separate **base image**, `docker/Dockerfile.base`, published as
`ghcr.io/detain/phlix-base`. The default `Dockerfile` (and the Hub repo's
`Dockerfile`) only carry the cheap application layers and start with:

```dockerfile
ARG PHLIX_BASE_IMAGE=ghcr.io/detain/phlix-base:latest
FROM ${PHLIX_BASE_IMAGE}
```

**Why:** editing the application Dockerfile (php config, composer steps,
source copy) no longer recompiles Swoole/UV — Docker pulls the prebuilt base
instead. The same base is reused by both **phlix-server** and **phlix-hub**, so
the extensions are compiled once instead of once per image.

**Who builds it:** the `docker-base` job in `.github/workflows/docker.yml`
builds and pushes the base (multi-arch). It runs on every workflow run but the
Swoole/UV compile layers are cached (GHA + registry), so it is a fast cache hit
unless `Dockerfile.base` actually changes. The `phlix-server` and `phlix-hub`
build jobs `needs: docker-base`, so the base is always fresh before they pull
it. The hub image is built by *this* (server) repo's workflow, so the base lives
here even though hub consumes it.

**HOST-5 (2026-11-05) precision:** the cache-hit guarantee above held only for
*local* changes while the base `FROM` floated on the `php:<ver>-cli-alpine`
tag — an upstream re-push of that tag re-rooted every chain key silently, and
a test-only commit paid a full 49m24s rebuild (38s with 8 CACHED layers when
the tag held). The `FROM` now carries an immutable `@sha256:` digest with a
rotation law (deliberate, security-reviewed moves only — see the comment in
`Dockerfile.base`), so an unrelated commit rides the cache again regardless of
upstream churn.

> The `ghcr.io/detain/phlix-base` package should be **public** (or readable by
> the workflow's `GITHUB_TOKEN`) so pull-request builds can pull it — PR runs
> build the base but do not push it, and fall back to the last published
> `:latest`.

> Scope note: only the Alpine `Dockerfile` uses the base image. `Dockerfile.nvidia`
> and `Dockerfile.intel` install PHP from apt and do **not** compile Swoole/UV,
> so they have no slow-compile problem and are left unchanged.

## Why the path layouts differ

The default image inherits from Docker's official `php:8.3-cli-alpine`, which
places PHP config under `/usr/local/etc/php/conf.d/` — the canonical layout
documented in the upstream `php` image.

The NVIDIA variant must inherit from `nvidia/cuda:*-ubuntu24.04` because the
CUDA runtime is only distributed for glibc-based distributions (Ubuntu/Debian).
The Intel variant must inherit from `ubuntu:24.04` because the
`intel-media-va-driver-non-free` package is only available on Debian/Ubuntu.

Neither HW-accel base image can use the upstream `php` image as a base, so
they install PHP via the Debian package layout (`/etc/php/8.3/cli/` — the CLI
scan dir, because the daemon is a CLI process; it used to be written to the
`fpm/` dir, which the application never reads, so every setting in
`docker/php.ini` was inert).

To keep operator-facing paths consistent across all three variants, the HW-accel
images symlink the Alpine-canonical path to their Debian-layout file:

```dockerfile
ln -sf /etc/php/8.3/cli/conf.d/99-phlix.ini /usr/local/etc/php/conf.d/zz-phlix.ini
```

This means tooling, documentation, and `docker exec` commands can target a
single canonical PHP-config location regardless of which variant is running.

## Composer install policy

All three Dockerfiles install dependencies in **two layers** so the vendor
tree caches across builds and is **not** invalidated by source-only edits:

```dockerfile
# Layer 1 — invalidated only when composer.{json,lock} change.
COPY composer.json composer.lock /var/www/html/
RUN composer install --no-dev --prefer-dist --no-scripts --no-autoloader

# Layer 2 — invalidated on every source edit, but cheap (no network).
COPY . /var/www/html/
RUN composer dump-autoload --no-dev --optimize
```

(That is `docker/Dockerfile`, the two-layer one. `Dockerfile.intel` and
`Dockerfile.nvidia` run a single `composer install --no-dev
--optimize-autoloader` after the source copy.)

**Practical consequence for contributors:** touching any file under `src/`,
`public/`, `config/`, or `migrations/` does NOT re-run `composer install`
and does NOT rebuild the swoole/uv layers below it. Touching
`composer.json` or `composer.lock` re-runs `composer install` and
everything downstream. The slow layers in this image are swoole and uv
(both compiled from source) — keep those at the top so they cache too.

**Composer failures fail the build.** The previous `|| true` suffix was removed
so CI surfaces missing/incompatible dependencies instead of producing a broken
image.

**`--ignore-platform-reqs` is gone from all three Dockerfiles (S163), and a
unit test keeps it out.** It was described here as harmless ("extensions are
installed earlier in the Dockerfile and verified at container start") and it was
not: `ext-ldap` is a HARD `composer.json` requirement, it was absent from every
image, the flag masked it at build time, and nothing verified it at container
start either — no container had ever started. `composer check-platform-reqs`
inside the built image is now an assertion in `scripts/docker-boot-smoke.sh`.

## Swoole build flags

`docker/Dockerfile.base` compiles swoole from source against the Alpine
runtime — NOT `docker/Dockerfile`, which only layers the application on
top of the finished base and says so itself ("editing this file does NOT
recompile the PHP extensions"). The compile-time `./configure` flags are
intentional — do not change them without reading this section first.

| Flag | Enables | Runtime requirement |
|---|---|---|
| `--enable-swoole` | Core coroutine runtime | — |
| `--enable-sockets` | PHP `sockets` ext integration (also installed via `docker-php-ext-install sockets` first; sockets headers must exist when swoole is compiled) | — |
| `--enable-mysqlnd` | Coroutine MySQL client | — |
| `--enable-swoole-curl` | Coroutine-friendly `curl_*` hooks | `apk add curl-dev` |
| `--enable-cares` | Async DNS via c-ares | `apk add c-ares-dev` |
| `--enable-swoole-pgsql` | Coroutine PostgreSQL client | `apk add postgresql-dev` |
| `--enable-swoole-sqlite` | Coroutine SQLite client | `apk add sqlite-dev` |
| `--with-openssl-dir=/usr` | TLS in coroutine contexts | `apk add openssl-dev` |
| `--with-nghttp2-dir=/usr` | HTTP/2 client/server | `apk add nghttp2-dev` |
| `--enable-zstd` | zstd compression for the HTTP server | `apk add zstd-dev` |
| `--enable-brotli` | brotli compression for the HTTP server | `apk add brotli-dev` |
| `--enable-swoole-coro-time` | Per-coroutine CPU-time accounting | — |
| `--enable-iouring` | io_uring-backed event loop | **NOT in the shipped image** — passed only under `--build-arg SWOOLE_IOURING=1`; when passed, needs `apk add liburing-dev` at build AND the two runtime gates in the caveat below |
| `--enable-uring-socket` | Use io_uring for socket I/O too | Same gate as `--enable-iouring`: behind `SWOOLE_IOURING`, default OFF |
| `--with-swoole-ssh2` | Coroutine SSH/SFTP client | `apk add libssh2-dev` |
| `--enable-swoole-ftp` | Coroutine FTP client (over SSL) | OpenSSL (already pulled in) |

**io_uring caveat (S163; measured in S200 — the note in
`docker/Dockerfile.base` is the canonical record).** The shipped image is
built with io_uring **OFF**: `ARG SWOOLE_IOURING=0` omits both flags, and
`php --ri swoole` on a published image prints no io_uring line at all.
The ONLY switch is that build-arg — there is no runtime ini directive and
no env variable, so flipping it means rebuilding the base, not
reconfiguring a container.

Building with `--build-arg SWOOLE_IOURING=1` is NOT a perf win on a stock
`docker run`. Two *stacked* blockers then hit the process, both **fatal
(exit 1)** — Swoole does NOT silently fall back to epoll once the flags
are compiled in:

1. **seccomp.** Docker's default profile blocks `io_uring_setup`,
   `io_uring_enter` and `io_uring_register`, so the ring never opens:
   `Iouring::Iouring(): Failed to initialize io_uring instance, Error:
   Operation not permitted`.
2. **kernel.** Lift seccomp and the ring DOES open — and Swoole 6.2.1's
   io_uring path rejects anything older than kernel **6.9** (it uses ops
   added there): `The Iouring::ftruncate() requires 6.9 or higher Linux
   kernel`. The old "5.6+ at runtime, older kernels fall back to epoll"
   claim in this file and in both installer scripts was **refuted by
   measurement**; 5.6 is where io_uring appeared, not where Swoole's path
   works.

So `--security-opt seccomp=unconfined` alone just swaps blocker 1 for
blocker 2 (and disables syscall filtering for the whole container, which
was never an option). Enable `SWOOLE_IOURING=1` only if BOTH gates are
cleared: a container runtime that permits the io_uring syscalls AND a host
kernel >= 6.9. Otherwise — the supported default — leave it off; the epoll
event loop is what every published image runs on, and nothing on the
Docker path is measurably worse for it.

**Flags we intentionally do NOT pass:**

- `--enable-swoole-thread` / `--enable-thread-context` — threaded swoole
  builds require ZTS PHP, and the upstream `php:8.3-cli-alpine` image is
  NTS. Mixing NTS PHP with thread-enabled swoole crashes at module
  init. If a future image switches to ZTS PHP, these can be revisited.
- `--enable-swoole-stdext` — replaces parts of PHP's `Standard`
  extension with coroutine versions. Considered experimental upstream
  and not safe in a general-purpose image (breaks third-party
  extensions that hook the same functions).

## Building locally

The default image needs the base image present. Either pull the published base
or build it once (the slow step — only needed when `Dockerfile.base` changes):

```bash
# Option A — pull the published base
docker pull ghcr.io/detain/phlix-base:latest

# Option B — build the base locally (compiles Swoole + UV, slow)
docker build -f docker/Dockerfile.base -t ghcr.io/detain/phlix-base:latest .
```

Then the application images build fast (no recompile):

```bash
docker build -f docker/Dockerfile        -t phlix-server:latest .
docker build -f docker/Dockerfile.nvidia -t phlix-server:nvidia .
docker build -f docker/Dockerfile.intel  -t phlix-server:intel .
```

To build against a base other than `ghcr.io/detain/phlix-base:latest`, pass
`--build-arg PHLIX_BASE_IMAGE=<ref>`. `docker compose` users can run
`docker compose build phlix-base` then `docker compose build phlix`.
(`Dockerfile.nvidia` / `Dockerfile.intel` do not use the base image.)

CI builds all three from `.github/workflows/docker.yml`. Build cache
uses both GitHub-Actions storage **and** the registry image itself:

```yaml
cache-from: type=gha,type=registry,ref=<image>:<tag>
cache-to:   type=gha,type=registry,ref=<image>:<tag>,mode=max
```

`mode=max` exports every intermediate layer (not just the final image),
which is what makes the swoole/uv layers reusable across PR builds.

## Alpine quirks

- **No `phpenmod`.** That helper ships with the Debian `php` packages.
  The upstream `php:8.3-cli-alpine` image uses `docker-php-ext-install`
  (or a hand-written `.ini` under `/usr/local/etc/php/conf.d/`) to wire
  extensions in — `phpenmod` does not exist on Alpine and shelling out to
  it will fail with `command not found`.
- **Use the `-dev` variant of every C library** swoole/uv/php-ext-* link
  against. Alpine ships runtime `.so` files in `<lib>` and headers in
  `<lib>-dev`; without the latter, `./configure` silently skips features
  (e.g. dropping `--enable-iouring` rather than failing). Every
  `apk add` line for swoole in the Dockerfile must mirror a flag above.
