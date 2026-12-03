<?php

use Phlix\Common\Logger\LogChannels;

/*
 * Handler routing (see StructuredLogger::setupHandlers()):
 *
 * Each handler may declare two optional gates that decide whether it
 * attaches to a given per-channel logger:
 *   - `channels`: list of channel names this handler serves. ABSENT (or an
 *     empty list) = attach to ALL channels.
 *   - `env`: name of an environment variable that must be truthy
 *     (1/true/yes/on) for the handler to attach. ABSENT = always attach.
 *
 * Without these gates every handler attaches to every channel, which is
 * what caused each debug/info record to be written to app.log + events.log
 * + plugins.log (3x write-amplification) and polluted the two subsystem
 * logs with unrelated application records (item-5b).
 *
 * ---------------------------------------------------------------------------
 * On-disk size policy (S130)
 * ---------------------------------------------------------------------------
 * Every file handler is now `size_rotating` (see SizeRotatingFileHandler),
 * which caps the ON-DISK SIZE of each log, not merely its daily file COUNT.
 * The previous `rotating_file` (Monolog RotatingFileHandler) rotated by day and
 * pruned by `max_files`, so the file count was bounded but no individual file
 * ever was — one chatty day (a six-hour media scan, an error storm) could grow
 * a single log without limit. Each handler now declares `max_file_size_mb` plus
 * `max_files`; the footprint is hard-bounded at (max_files + 1) *
 * max_file_size_mb MB:
 *   - app.log     — (14 + 1) * 16 MB = 240 MB
 *   - error.log   — (10 + 1) *  8 MB =  88 MB
 *   - audit.log   — (14 + 1) *  4 MB =  60 MB
 *   - events.log  — ( 7 + 1) *  4 MB =  32 MB
 *   - plugins.log — ( 7 + 1) *  4 MB =  32 MB
 *   - estate worst case ≈ 452 MB, bounded, vs unbounded before.
 * The active file keeps a stable name (`app.log`, …); rolled shards take a
 * `.1`, `.2`, … numeric suffix, and the admin log viewer now lists those
 * shards alongside the active file (once-013), so rotated history stays
 * inspectable from the UI instead of silently disappearing from the listing.
 *
 * ---------------------------------------------------------------------------
 * Production log LEVEL for the general app.log (S130)
 * ---------------------------------------------------------------------------
 * The `file` handler is deliberately at `info`, NOT `debug`. Debug was never a
 * considered production choice — it was the shipped default — and it is the
 * lever behind the scan-time log volume S96 first had to cut a caller for. The
 * decision, and what is still visible with it, is stated here per the S130 land-
 * mine (do not reduce level and add rotation without saying what an operator can
 * still see during a six-hour scan):
 *
 *   AT `info`, during a long (multi-hour) library scan an operator running
 *   `tail -f .logs/app.log` (or the admin Logs view) STILL SEES, for the video
 *   and music scanners alike:
 *     - every INFO line: the scan start/complete summaries, per-item "added"/
 *       "updated" milestones the scanner emits at info, adoption/prune tallies;
 *     - every WARNING and ERROR line: skipped/failed files, missing paths,
 *       "no present files for this root, refusing to bulk-delete" guards,
 *       metadata/EXIF failures, DB errors — the whole actionable signal set;
 *     - every record above error (critical/alert/emergency).
 *   What is DROPPED is only the DEBUG per-item chatter (the verbose "indexing
 *   <file>", per-track progress and similar trace lines). The scanners' own
 *   diagnostic structure — their info/warning/error output — is UNCHANGED, so
 *   the video scanner's precedent observability that S96 used as its reference
 *   is preserved, and the music scanner's error reporting is untouched.
 *   When that dropped debug detail IS needed, it is a one-line, deliberate,
 *   per-handler change of `'level' => 'debug'` here — and because app.log is now
 *   size-bounded, turning debug back on can no longer fill the disk.
 *
 *   Note the standing caveat unrelated to level: music logging is not visible in
 *   an interactive journal because the scanner runs under systemd `PrivateTmp`;
 *   it is written to app.log (this handler) which lives in `.logs/` on the host.
 *   That PrivateTmp visibility concern is out of scope for S130 (a systemd
 *   concern, tracked separately) — the change here is level + size bound only.
 *
 * Resulting routing:
 *   - app.log     — ALL channels, INFO and above (the general app log; the
 *                   deliberate production floor, size-bounded).
 *   - error.log   — ALL error-and-above records from ALL channels (error
 *                   aggregation across the whole app), size-bounded.
 *   - audit.log   — ONLY the AUDIT channel at INFO, `fixed_level`-pinned so
 *                   incident floors can never silence the failed-auth trail
 *                   (once-013); size-bounded. AUDIT records still also land in
 *                   app.log/error.log through the untagged handlers above —
 *                   the dedicated sink is for retention, not exclusion.
 *   - events.log  — ONLY the EVENTS channel, and ONLY when
 *                   PHLIX_DEBUG_EVENTS is truthy; otherwise stays empty.
 *                   Size-bounded even when enabled.
 *   - plugins.log — ONLY the PLUGINS channel (plugin lifecycle), size-bounded.
 *   - stdout      — ALL channels when PHLIX_LOG_STDOUT is truthy (R14-09):
 *                   the same records app.log gets, pushed to php://stdout so
 *                   journald and Docker log drivers can see them. The file
 *                   handlers above keep working; this handler ADDS a sink,
 *                   it never replaces one. Unset ⇒ zero behavior change.
 *                   Container posture (SH-024): the file paths above are
 *                   repo-relative (.logs/ INSIDE the image layer), so in
 *                   Docker the durable app-record channel IS stdout — the
 *                   runtime Dockerfiles now set PHLIX_LOG_STDOUT=1 in the
 *                   image, and /var/phlix/logs carries supervisord captures
 *                   only. systemd hosts are unaffected (they keep .logs/ on
 *                   the host filesystem).
 *
 * LEVEL OVERRIDE (R3-08): PHLIX_LOG_LEVEL (debug/info/notice/warning|warn/
 * error/critical/alert/emergency, case-insensitive) overrides the `level`
 * below for every handler when set — `debug` to see everything the code
 * emits, `error` to shrink noise during an incident. An unknown value fails
 * soft: the shipped levels below stay in force. Read at logger construction
 * ⇒ changing it is a process-restart operation.
 * EXCEPTION (once-013): handlers carrying `fixed_level` (the audit sink) are
 * pinned by PURPOSE and EXEMPT from the knob — an operator shrinking app.log
 * during an incident must never be able to erase the security trail.
 *
 * SILENT-DEATH FALLBACK (once-014): if a channel resolves to ZERO handlers
 * (logger.php unreadable, or every handler channel/env-gated off for it),
 * StructuredLogger emits a one-time stderr notice and attaches a php://stderr
 * sink instead of discarding every record forever; a write failure swallowed
 * by the WhatFailureGroup wrapper likewise emits one rate-limited notice per
 * 60 s — the wrapper still never throws (PHP 8.5 + Swoole hazard law holds).
 *
 * NOTE: there is deliberately no top-level `default` handler key. app.log's
 * catch-all behavior comes purely from the `file` handler carrying no
 * `channels` tag (untagged = attaches to every channel); nothing in
 * StructuredLogger::setupHandlers() reads a `default` key, so adding one
 * would only imply routing behavior that does not exist.
 */
return [
    'handlers' => [
        // General application log — every channel, INFO and above (see the
        // S130 level rationale above), size-bounded at 240 MB worst case.
        'file' => [
            'type' => 'size_rotating',
            'path' => __DIR__ . '/../.logs/app.log',
            'max_files' => 14,
            'max_file_size_mb' => 16,
            'level' => 'info',
        ],
        // Error aggregation — every channel, error level and above.
        // Size-bounded at 88 MB worst case (an error storm cannot grow it past
        // the ceiling; the oldest shards roll off first).
        'error' => [
            'type' => 'size_rotating',
            'path' => __DIR__ . '/../.logs/error.log',
            'max_files' => 10,
            'max_file_size_mb' => 8,
            'level' => 'error',
        ],
        // Dedicated audit sink (once-013): AUDIT records used to share app.log's
        // rotating file and were floored to silence whenever an operator set
        // PHLIX_LOG_LEVEL=error mid-incident — i.e. exactly when the failed-auth
        // trail mattered most. `fixed_level` pins this handler INFO-by-purpose,
        // exempt from the knob; the channel tag keeps it audit-only; size-bounded
        // at 60 MB. The audit handler TYPE (Monolog RotatingFileHandler by day)
        // stays available in createHandler but the shipped config prefers the
        // size-bounded shape, like every other stream (S130 census).
        'audit' => [
            'type' => 'size_rotating',
            'path' => __DIR__ . '/../.logs/audit.log',
            'max_files' => 14,
            'max_file_size_mb' => 4,
            'level' => 'info',
            'fixed_level' => 'info',
            'channels' => [LogChannels::AUDIT],
        ],
        // PSR-14 event-dispatch debug log. Scoped to the EVENTS channel and
        // active only when PHLIX_DEBUG_EVENTS is truthy; otherwise the file
        // stays empty. Debug is fine here precisely because the handler is
        // env-gated OFF by default AND now size-bounded at 32 MB even when on.
        'events' => [
            'type' => 'size_rotating',
            'path' => __DIR__ . '/../.logs/events.log',
            'max_files' => 7,
            'max_file_size_mb' => 4,
            'level' => 'debug',
            'channels' => [LogChannels::EVENTS],
            'env' => LogChannels::DEBUG_EVENTS_ENV,
        ],
        // Plugin lifecycle log — install / enable / disable / uninstall
        // events, manifest validation failures, composer-runner output,
        // signature verification. Scoped to the PLUGINS channel, size-bounded
        // at 32 MB. Introduced in step A.4.
        'plugins' => [
            'type' => 'size_rotating',
            'path' => __DIR__ . '/../.logs/plugins.log',
            'max_files' => 7,
            'max_file_size_mb' => 4,
            'level' => 'debug',
            'channels' => [LogChannels::PLUGINS],
        ],
        // R14-09 — container/journal visibility sink. Gated OFF by default
        // (env), attaches to ALL channels when PHLIX_LOG_STDOUT is truthy,
        // and mirrors the app.log floor so `docker logs` / `journalctl -u
        // phlix-server` show exactly what app.log shows. No size policy
        // applies — stdout is not an on-disk file; the log driver owns
        // retention. The file handlers above remain attached.
        'stdout' => [
            'type' => 'stream',
            'path' => 'php://stdout',
            'level' => 'info',
            'env' => LogChannels::LOG_STDOUT_ENV,
        ],
    ],
    // once-012: correlation. The request id minted at the HTTP boundary and the
    // auth-verified user id ride the coroutine context; attaching them to every
    // record's `extra` is what makes app.log searchable per request/per actor.
    'processors' => [
        'request_id' => true,
        'user_id' => true,
    ],
];
