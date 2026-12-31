<?php

/**
 * Phlix media server component: Logger.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Common\Logger;

use Monolog\Handler\HandlerInterface;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\WhatFailureGroupHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Monolog\Processor\PsrLogMessageProcessor;
use Phlix\Common\Env\EnvConfig;
use Psr\Log\LoggerInterface;
use Stringable;
use support\Context;
use Throwable;

/**
 * Phlix wrapper around Monolog 3 that exposes a PSR-3 surface while
 * also accepting Monolog {@see Level} objects directly.
 *
 * Config shape (`array<string, mixed>`):
 * ```
 * [
 *     'handlers' => [
 *         '<name>' => [
 *             'type' => 'rotating_file'|'size_rotating'|'stream'|'error'|'audit',
 *             'path' => string,
 *             'level' => string, // optional, defaults to 'debug'; the env
 *                                 // knob PHLIX_LOG_LEVEL (LogChannels::LOG_LEVEL_ENV)
 *                                 // overrides it for EVERY level-driven
 *                                 // handler when set to a valid name (R3-08).
 *             'fixed_level' => string, // optional; PINNED by purpose — EXEMPT
 *                                 // from the knob (the audit sink: its trail
 *                                 // must survive incident floors, once-013).
 *             'max_files' => int, // optional
 *             'max_file_size_mb' => int, // optional; size_rotating only — the
 *                                        // per-file byte ceiling. Total on-disk
 *                                        // size is hard-bounded at
 *                                        // (max_files + 1) * max_file_size_mb MB.
 *             'channels' => string[], // optional; channels this handler
 *                                     // serves. ABSENT/empty = all channels.
 *             'env' => string, // optional; name of an env var that must be
 *                              // truthy for the handler to attach.
 *         ],
 *         ...
 *     ],
 *     'processors' => [
 *         'request_id' => bool,
 *         'user_id' => bool,
 *     ],
 *     // Attribution: a user_id is never harvested from ambient globals
 *     // (phlix-server-platform-053 — the former session-superglobal arm was
 *     // dead surface). The auth-VERIFIED identity is published PER-REQUEST
 *     // into the coroutine context at the HTTP boundary (once-012 — same key
 *     // as \Phlix\Server\Http\RequestContext::setUserId(); coroutine context
 *     // is request-scoped, NOT ambient) and the user_id processor attaches
 *     // it as extra. Callers that know a different subject still pass
 *     // explicit context (what {@see AuditLogger} does at every call site).
 * ]
 * ```
 *
 * Handler routing: a handler attaches to this logger only when its
 * `channels` gate admits {@see $channel} AND its `env` gate is satisfied.
 * This keeps subsystem logs (events.log, plugins.log) scoped to their own
 * channels instead of receiving every application record, and avoids the
 * write-amplification of pushing all handlers onto every channel.
 *
 * @package Phlix\Common\Logger
 */
class StructuredLogger implements LoggerInterface
{
    /**
     * Level names {@see envLevelOverride()} accepts from
     * LogChannels::LOG_LEVEL_ENV — exactly the vocabulary {@see mapLevel()}
     * understands, so the knob can never resolve to mapLevel()'s silent
     * `info` fallback: an unknown name is rejected as "unset" instead.
     *
     * @var list<string>
     */
    private const LEVEL_NAMES = [
        'debug', 'info', 'notice', 'warning', 'warn',
        'error', 'critical', 'alert', 'emergency',
    ];

    /**
     * Coroutine-context keys (once-012). CONTEXT_USER_ID carries the SAME
     * literal as \Phlix\Server\Http\RequestContext::KEY_USER_ID — pinned by
     * RequestCorrelationTest so the two can never drift. The literals live on
     * the logger to keep Common\Logger from importing the Server namespace.
     */
    public const CONTEXT_REQUEST_ID = 'phlix.requestId';
    public const CONTEXT_USER_ID = 'phlix.userId';

    /**
     * Rate window for the swallowed-write-failure stderr notice (once-014):
     * the failure stays invisible for AT MOST this long, not forever.
     */
    private const WRITE_FAILURE_NOTICE_WINDOW_NS = 60_000_000_000;

    /** @var bool once-per-process latch for the zero-handler notice (once-014) */
    private static bool $zeroHandlerNoticed = false;

    /** @var float hrtime() ns of the last swallowed-write notice (once-014) */
    private static float $lastWriteFailureNoticeNs = 0.0;

    /** @var string|null per-process stable request-id fallback (once-012) */
    private static ?string $processFallbackRequestId = null;

    private Logger $logger;
    private string $channel;
    /** @var array<string, mixed> */
    private array $config;

    /**
     * Latched answer of {@see self::isDebug()}. Null until first asked.
     *
     * Safe to memoise: the handler set is frozen at construction —
     * setupHandlers() runs in the ctor (including the once-014 zero-handler
     * fallback sink) and the inner Monolog logger is private with no
     * push/pop surface — and the PHLIX_LOG_LEVEL floor is by contract a
     * construction-time read (R3-08: "changing it is a process-restart
     * operation").
     */
    private ?bool $debugCapable = null;

    /**
     * @param array<string, mixed> $config Logger config — see class docblock for shape.
     */
    public function __construct(string $channel, array $config)
    {
        $this->channel = $channel;
        $this->config = $config;
        $this->logger = new Logger($channel);
        // Monolog's infinite-loop guard tracks recursion depth per PHP Fiber, but
        // Swoole coroutines are NOT Fibers — so it falls back to a single shared
        // counter on this (container-singleton) logger. Under SWOOLE_HOOK_ALL a
        // handler's file write yields the coroutine mid-addRecord, letting a
        // concurrent coroutine re-enter the same logger instance; the shared
        // counter then reaches 3 and Monolog falsely "detects an infinite logging
        // loop" and DROPS the record. No handler or processor here emits its own
        // log, so there is no real cycle to detect — disable the guard.
        $this->logger->useLoggingLoopDetection(false);

        $this->setupHandlers();
        $this->setupProcessors();
    }

    private function setupHandlers(): void
    {
        $handlers = $this->config['handlers'] ?? [];
        $attached = 0;
        if (is_array($handlers)) {
            foreach ($handlers as $handlerConfig) {
                if (!is_array($handlerConfig)) {
                    continue;
                }
                /** @var array<string, mixed> $handlerConfig */
                if (!$this->handlerAppliesToChannel($handlerConfig)) {
                    continue;
                }
                if (!$this->handlerEnvEnabled($handlerConfig)) {
                    continue;
                }
                $handler = $this->createHandler($handlerConfig);
                // The handler's level is already set via its constructor by
                // createHandler(); Monolog's HandlerInterface does not expose
                // setLevel() so we cannot adjust it here generically.
                //
                // Wrap every routed handler in a WhatFailureGroupHandler so an
                // exception thrown during the inner handler's write can NEVER
                // propagate out of the logger. This defuses a PHP 8.5 + Swoole
                // coroutine hazard: Monolog's StreamHandler installs a temporary
                // set_error_handler() around its fwrite() and THROWS
                // "Writing to the log file failed: <msg>" if ANY error is captured
                // during that window. set_error_handler() is process-global, so an
                // E_DEPRECATED emitted by a DIFFERENT coroutine that happens to run
                // while our write is in flight (e.g. workerman/mysql's PDO connect,
                // or any deprecated no-op) is captured here and turns a SUCCESSFUL
                // write into a spurious throw -> unhandled worker exception -> 500.
                // The fwrite has already landed, so swallowing the throw loses no
                // record. Routing is unaffected: the channel/env gates above decide
                // WHICH handlers attach, and the wrapper delegates isHandling()
                // (hence per-handler level filtering, e.g. error.log's Error gate)
                // to its single inner handler transparently.
                //
                // Since once-014 the wrapper also counts what it swallows and
                // emits one rate-limited stderr notice per window via
                // noticeSwallowedWriteFailure(): silence stops being
                // forever-invisible; the wrapper still NEVER throws.
                $this->logger->pushHandler(new class ([$handler]) extends WhatFailureGroupHandler {
                    #[\Override]
                    public function handle(LogRecord $record): bool
                    {
                        foreach ($this->handlers as $inner) {
                            try {
                                $inner->handle($record);
                            } catch (Throwable $throwable) {
                                StructuredLogger::noticeSwallowedWriteFailure($throwable);
                            }
                        }

                        return false === $this->bubble;
                    }

                    /**
                     * 2026-12-16 (psalm 6.21.5 absorb): MissingOverrideAttribute and
                     * MoreSpecificImplementedParamType pull opposite ways here. Monolog's
                     * concrete bases (Handler/GroupHandler/WhatFailureGroupHandler) loosen
                     * handleBatch's docblock to array<array-key, mixed>, but the batch is
                     * forwarded straight to HandlerInterface::handleBatch(), which phpstan
                     * types array<LogRecord> — widening the parameter here would move the
                     * unsoundness from the tool into the call (phpstan argument.type). The
                     * narrower docblock is the honest type for what this belt wraps; the
                     * LSP variance is Monolog's own base-vs-interface inconsistency, so it
                     * is suppressed with evidence, not papered over.
                     *
                     * @psalm-suppress MoreSpecificImplementedParamType
                     * @param array<array-key, LogRecord> $records
                     */
                    #[\Override]
                    public function handleBatch(array $records): void
                    {
                        foreach ($this->handlers as $inner) {
                            try {
                                $inner->handleBatch($records);
                            } catch (Throwable $throwable) {
                                StructuredLogger::noticeSwallowedWriteFailure($throwable);
                            }
                        }
                    }
                });
                $attached++;
            }
        }

        if ($attached === 0) {
            // once-014: an empty handler set (config unreadable, or every
            // handler channel/env-gated off for this channel) used to mean
            // Monolog silently discarded EVERY record — logging died with no
            // trace. Now: one stderr notice per process, and a real
            // php://stderr sink so records keep flowing regardless.
            if (!self::$zeroHandlerNoticed) {
                self::$zeroHandlerNoticed = true;
                // census: S-server-once-26 allow-list — logging machinery; a channel
                // logger from inside the logger would recurse.
                error_log('[phlix-logger] zero-handler log config for channel '
                    . $this->channel
                    . ' — attaching one-time php://stderr fallback (further notices suppressed)');
            }
            $this->logger->pushHandler(new WhatFailureGroupHandler([
                new StreamHandler('php://stderr', Level::Debug),
            ]));
        }
    }

    /**
     * Whether a handler should attach to this logger's channel.
     *
     * A handler with no `channels` key — or a non-array / empty one —
     * applies to ALL channels, preserving the historical behavior for the
     * general application log (app.log) and the error-aggregation log
     * (error.log). When `channels` is a non-empty list, the handler
     * attaches only when this logger's own channel is a member.
     *
     * @param array<string, mixed> $config
     */
    private function handlerAppliesToChannel(array $config): bool
    {
        $channels = $config['channels'] ?? null;
        if (!is_array($channels) || $channels === []) {
            return true;
        }
        return in_array($this->channel, $channels, true);
    }

    /**
     * Whether a handler's `env` gate (if any) is satisfied.
     *
     * A handler with no `env` key always attaches. When `env` names an
     * environment variable, the handler attaches only when that variable
     * holds a true word under the estate's single env-bool law
     * ({@see EnvConfig::bool}, E-04) — the very reader
     * {@see \Phlix\Common\Events\EventDispatcherFactory::debugEnabled()}
     * calls, so both subsystems agree on the same PHLIX_DEBUG_EVENTS switch
     * by sharing one implementation, not by copying its word list.
     *
     * @param array<string, mixed> $config
     */
    private function handlerEnvEnabled(array $config): bool
    {
        $envVar = $config['env'] ?? null;
        if (!is_string($envVar) || $envVar === '') {
            return true;
        }

        return EnvConfig::bool($envVar);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createHandler(array $config): HandlerInterface
    {
        $type = self::stringOption($config, 'type', 'rotating_file');
        $path = self::stringOption($config, 'path', 'php://stdout');
        // R3-08: PHLIX_LOG_LEVEL overrides the per-handler floor for EVERY
        // LEVEL-DRIVEN handler; `fixed_level` pins a handler by PURPOSE and is
        // EXEMPT from the knob — the audit sink needs its trail to survive
        // incident floors (once-013). The legacy `error`/`audit` type branches
        // below remain fixed by construction. Unknown or empty env value fails
        // SOFT: the config level stands, the boot never dies on a typo in a
        // deploy file.
        $fixedLevel = self::stringOption($config, 'fixed_level', '');
        $effectiveLevel = $fixedLevel !== ''
            ? $fixedLevel
            : (self::envLevelOverride() ?? self::stringOption($config, 'level', 'debug'));
        $level = $this->mapLevel($effectiveLevel);

        switch ($type) {
            case 'rotating_file':
                return new RotatingFileHandler(
                    $path,
                    self::intOption($config, 'max_files', 30),
                    $level
                );

            case 'stream':
                return new StreamHandler(
                    $path,
                    $level
                );

            case 'size_rotating':
                // Byte-capped rotation (S130): max_file_size_mb is the per-file
                // ceiling; the on-disk footprint is hard-bounded at
                // (max_files + 1) * max_file_size_mb MB.
                return new SizeRotatingFileHandler(
                    $path,
                    self::intOption($config, 'max_files', 14),
                    self::intOption($config, 'max_file_size_mb', 16) * 1024 * 1024,
                    $level
                );

            case 'error':
                return new RotatingFileHandler(
                    $path,
                    self::intOption($config, 'max_files', 30),
                    Level::Error
                );

            case 'audit':
                return new RotatingFileHandler(
                    $path,
                    self::intOption($config, 'max_files', 90),
                    Level::Info
                );

            default:
                return new StreamHandler('php://stdout', Level::Debug);
        }
    }

    private function setupProcessors(): void
    {
        $this->logger->pushProcessor(new PsrLogMessageProcessor());

        // Note: In Monolog 3, context is handled natively by PsrLogMessageProcessor
        // and the Logger's log() method. The 'context' processor config is kept for
        // backwards compatibility but no longer adds a separate processor.

        $processors = $this->config['processors'] ?? [];
        if (!is_array($processors)) {
            return;
        }

        if (!empty($processors['request_id'])) {
            $this->logger->pushProcessor(static function (LogRecord $record): LogRecord {
                $extra = $record->extra;
                $extra['request_id'] = self::resolveRequestId();
                return $record->with(extra: $extra);
            });
        }

        if (!empty($processors['user_id'])) {
            // once-012: attach the auth-VERIFIED identity published per-request
            // into the coroutine context at the HTTP boundary. Request-scoped,
            // not an ambient global; anonymous requests carry no user_id extra.
            $this->logger->pushProcessor(static function (LogRecord $record): LogRecord {
                $userId = Context::get(self::CONTEXT_USER_ID);
                if (!is_string($userId) || $userId === '') {
                    return $record;
                }
                $extra = $record->extra;
                $extra['user_id'] = $userId;
                return $record->with(extra: $extra);
            });
        }
    }

    /**
     * Resolution order (once-012): the per-request id published at the HTTP
     * boundary, then the trusted X-Request-Id server var (legacy/manual paths),
     * then ONE stable per-process fallback — never a fresh id per record, so
     * records of one request actually correlate.
     */
    private static function resolveRequestId(): string
    {
        $contextValue = Context::get(self::CONTEXT_REQUEST_ID);
        if (is_string($contextValue) && $contextValue !== '') {
            return $contextValue;
        }

        $headerValue = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
        if (is_string($headerValue) && $headerValue !== '') {
            return $headerValue;
        }

        if (self::$processFallbackRequestId === null) {
            self::$processFallbackRequestId = 'proc-' . bin2hex(random_bytes(8));
        }

        return self::$processFallbackRequestId;
    }

    /**
     * once-014: stderr notice for a log-write failure swallowed by the
     * WhatFailureGroup wrapper — at most one per rate window per process, so
     * a dead sink stays loud enough without flooding.
     */
    public static function noticeSwallowedWriteFailure(Throwable $throwable): void
    {
        $nowNs = hrtime(true);
        if (($nowNs - self::$lastWriteFailureNoticeNs) < self::WRITE_FAILURE_NOTICE_WINDOW_NS) {
            return;
        }
        self::$lastWriteFailureNoticeNs = $nowNs;
        // census: S-server-once-26 allow-list — logging machinery; a channel
        // logger from inside the logger would recurse.
        error_log('[phlix-logger] swallowed log-write failure: '
            . $throwable->getMessage()
            . ' (further failures suppressed for 60s)');
    }

    /**
     * Test seam: re-arm the once-per-process / rate-window notice latches so
     * each case can observe the FIRST notice honestly.
     */
    public static function resetLoggingDeathNotices(): void
    {
        self::$zeroHandlerNoticed = false;
        self::$lastWriteFailureNoticeNs = 0.0;
    }

    private function mapLevel(string $level): Level
    {
        return match (strtolower($level)) {
            'debug' => Level::Debug,
            'info' => Level::Info,
            'notice' => Level::Notice,
            'warning', 'warn' => Level::Warning,
            'error' => Level::Error,
            'critical' => Level::Critical,
            'alert' => Level::Alert,
            'emergency' => Level::Emergency,
            default => Level::Info,
        };
    }

    /**
     * The validated `PHLIX_LOG_LEVEL` override, or null when the knob is
     * unset/empty/unrecognized (fail-soft — R3-08; see LogChannels).
     */
    private static function envLevelOverride(): ?string
    {
        $raw = getenv(LogChannels::LOG_LEVEL_ENV);
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $name = strtolower(trim($raw));

        return in_array($name, self::LEVEL_NAMES, true) ? $name : null;
    }

    /**
     * The one-shot boot disclosure for a knob-forced sub-info global floor
     * (playback-lag cure C4, INV-A P2) — the resolver {@see
     * self::verboseFloorLevel()} plus its warning copy.
     *
     * PHLIX_LOG_LEVEL went LIVE in 4ab3ffc3: at `debug` EVERY level-driven
     * handler loosens, so each served request pays ~10 synchronous Monolog
     * writes, and with PHLIX_LOG_STDOUT those writes can BLOCK the event
     * loop on docker json-file backpressure (a whole worker stalls on a
     * log drain, not just the logging request). The cure is DISCLOSURE, not
     * an override: the operator's knob always wins; this line makes its
     * per-request price visible exactly once per boot, emitted by start.php
     * in the master before fork (never per-worker).
     *
     * @return string|null The warning text when the resolved global floor is
     *         below info, null when there is nothing to say.
     */
    public static function verboseFloorDisclosure(): ?string
    {
        $level = self::verboseFloorLevel();
        if ($level === null) {
            return null;
        }

        return 'boot disclosure: ' . LogChannels::LOG_LEVEL_ENV . '=' . $level
            . ' lowers every level-driven handler below info — each served request then pays'
            . ' ~10 synchronous Monolog writes, and PHLIX_LOG_STDOUT can block the event loop on'
            . ' log backpressure; intended for diagnosis windows, not steady-state playback hosts.';
    }

    /**
     * The knob-resolved floor name when it is strictly below info, else null.
     * Of {@see self::LEVEL_NAMES} the accepted vocabulary has exactly one
     * sub-info entry; an inert knob (unset/empty/unknown — null override)
     * is NOT a knob-induced floor and stays silent by law, keeping the
     * one-shot boot line meaningful.
     */
    private static function verboseFloorLevel(): ?string
    {
        $override = self::envLevelOverride();

        return $override === 'debug' ? $override : null;
    }

    #[\Override]
    public function emergency(string|Stringable $message, array $context = []): void
    {
        $this->log(Level::Emergency, $message, $context);
    }

    #[\Override]
    public function alert(string|Stringable $message, array $context = []): void
    {
        $this->log(Level::Alert, $message, $context);
    }

    #[\Override]
    public function critical(string|Stringable $message, array $context = []): void
    {
        $this->log(Level::Critical, $message, $context);
    }

    #[\Override]
    public function error(string|Stringable $message, array $context = []): void
    {
        $this->log(Level::Error, $message, $context);
    }

    #[\Override]
    public function warning(string|Stringable $message, array $context = []): void
    {
        $this->log(Level::Warning, $message, $context);
    }

    #[\Override]
    public function notice(string|Stringable $message, array $context = []): void
    {
        $this->log(Level::Notice, $message, $context);
    }

    #[\Override]
    public function info(string|Stringable $message, array $context = []): void
    {
        $this->log(Level::Info, $message, $context);
    }

    #[\Override]
    public function debug(string|Stringable $message, array $context = []): void
    {
        $this->log(Level::Debug, $message, $context);
    }

    /**
     * Whether a DEBUG record emitted on this channel would reach a handler.
     *
     * The gate for CALL-SITE debug-summary building (phlix-server-http-062):
     * a message string concatenated/sprintf'd eagerly and then dropped by
     * Monolog's per-handler level filter still paid its build cost on every
     * request. Wrap the build in `if ($logger->isDebug()) { ... }` and the
     * cost is paid only when the record can actually land.
     *
     * Delegates to Monolog's own isHandling() over the attached (already
     * channel- and env-routed, level-resolved) handler set, so it agrees
     * with what debug() would really do — including the once-014 zero-handler
     * stderr fallback, which is attached at construction and therefore
     * included in the answer. The result is latched per instance (see
     * {@see $debugCapable} for why that is safe).
     */
    public function isDebug(): bool
    {
        if ($this->debugCapable === null) {
            $this->debugCapable = $this->logger->isHandling(Level::Debug);
        }

        return $this->debugCapable;
    }

    /**
     * PSR-3 compatible log entrypoint. `$level` may be a Monolog Level enum,
     * a PSR-3 level string (e.g. "info", "warning"), or an int (PSR-3 numeric
     * level). All are normalized to a Monolog Level.
     *
     * @param mixed              $level
     * @param string|Stringable  $message
     * @param array<array-key, mixed> $context Widened from array<string,mixed> to
     *        match Psr\Log\LoggerInterface::log() exactly — an override may not
     *        narrow a parameter type (LSP), and a caller holding the interface is
     *        free to pass an integer-keyed array.
     */
    #[\Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $context['channel'] = $this->channel;
        $resolvedLevel = $this->resolveLevel($level);
        $this->logger->log($resolvedLevel, (string) $message, $context);
    }

    /**
     * Normalize a mixed level argument into a Monolog {@see Level}.
     */
    private function resolveLevel(mixed $level): Level
    {
        if ($level instanceof Level) {
            return $level;
        }
        if (is_string($level)) {
            return $this->mapLevel($level);
        }
        if (is_int($level)) {
            return $this->mapLevel(self::levelNameFromInt($level));
        }
        if ($level instanceof Stringable) {
            return $this->mapLevel((string) $level);
        }
        return Level::Info;
    }

    private static function levelNameFromInt(int $level): string
    {
        return match ($level) {
            Level::Emergency->value => 'emergency',
            Level::Alert->value     => 'alert',
            Level::Critical->value  => 'critical',
            Level::Error->value     => 'error',
            Level::Warning->value   => 'warning',
            Level::Notice->value    => 'notice',
            Level::Info->value      => 'info',
            Level::Debug->value     => 'debug',
            default                 => 'info',
        };
    }

    /**
     * Read a string option from an untyped config sub-array, falling back
     * to a default when missing or of the wrong type.
     *
     * @param array<string, mixed> $config
     */
    private static function stringOption(array $config, string $key, string $default): string
    {
        $value = $config[$key] ?? $default;
        return is_string($value) ? $value : $default;
    }

    /**
     * Read an int option from an untyped config sub-array, falling back to
     * a default when missing or of the wrong type.
     *
     * @param array<string, mixed> $config
     */
    private static function intOption(array $config, string $key, int $default): int
    {
        $value = $config[$key] ?? $default;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        return $default;
    }
}
