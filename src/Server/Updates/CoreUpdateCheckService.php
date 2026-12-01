<?php

/**
 * Phlix media server component: Updates.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Updates;

use Phlix\Admin\SettingsRepository;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Version;
use Throwable;

/**
 * Core (server application) update check — S74 / updates.md #48.
 *
 * Fetches the repository's root `VERSION` marker and compares it against the
 * compiled {@see Version::STRING} constant. The outcome is PERSISTED in
 * `server_settings` so the admin HTTP surface can answer
 * `GET /api/v1/admin/updates/status` from the database with **no outbound I/O
 * inside an HTTP handler**. Fetches are DISPATCHED on the event loop and never
 * awaited by a request: the periodic one comes from the count=1
 * `phlix-background-timers` worker ({@see CoreUpdateCheckWorker}); S273's
 * `POST /api/v1/admin/updates/check` dispatches one immediately and answers
 * 202 while the transport is still in flight.
 *
 * ## Persistence
 *
 * Three `server_settings` rows carry the check RESULT. They are read back
 * through `getOverride()` (not `getEffective()`), so they need no
 * `config/updates.php` default and can never be confused with a knob:
 *
 *  - `updates.latest_version`   — last successfully fetched marker.
 *  - `updates.last_checked_at`  — unix time of the last COMPLETED check.
 *  - `updates.last_error`       — error text of the last failed check (`''` when clean).
 *
 * The one genuine setting, `updates.check_enabled`, IS resolved as an
 * *effective* value (override → `config/updates.php` default), so an admin
 * toggle applies to the very next poll with no restart.
 *
 * ## What this class will never do
 *
 * It does not, and must not, apply an update: no git, no composer, no
 * systemctl, no shelling out at all. {@see status()} surfaces `updateCommand` —
 * a copy-to-clipboard one-liner the operator runs on the box themselves.
 *
 * @package Phlix\Server\Updates
 * @since   S74 (core update check)
 */
final class CoreUpdateCheckService
{
    /** Effective setting: master switch for the periodic check. */
    public const SETTING_CHECK_ENABLED = 'updates.check_enabled';

    /** Persisted result: last successfully fetched marker version. */
    public const STATE_LATEST_VERSION = 'updates.latest_version';

    /** Persisted result: unix timestamp of the last completed check. */
    public const STATE_LAST_CHECKED_AT = 'updates.last_checked_at';

    /** Persisted result: error text of the last failed check (empty string = clean). */
    public const STATE_LAST_ERROR = 'updates.last_error';

    /**
     * Accepted shape of a version marker: semver, optional leading `v`,
     * optional pre-release / build metadata.
     */
    private const MARKER_PATTERN = '/^v?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?)$/';

    /**
     * Completion callbacks for the in-flight dispatches, keyed by dispatch id.
     *
     * A PER-DISPATCH queue rather than one shared slot: a fetcher is not
     * required to call back synchronously, so the count=1 background-timer
     * worker and an admin's `checkNow()` can be in flight at the same time on
     * one instance — with a single slot the later dispatch would silently
     * overwrite, or the earlier completion clear, the other caller's callback.
     * Each entry fires exactly once, when the fetch it belongs to completes
     * ({@see complete()}), so the queue cannot grow without bound
     * (resident-memory rule).
     *
     * @var array<int, callable(CoreUpdateStatus):void>
     */
    private array $pendingCompletions = [];

    /**
     * Monotonic id of the most recent dispatch — the key into
     * {@see self::$pendingCompletions} the completion retrieves.
     */
    private int $nextDispatchId = 0;

    /**
     * @param SettingsRepository            $settings       Server settings store (defaults + overrides + result rows).
     * @param VersionMarkerFetcherInterface $fetcher        Non-blocking marker fetcher.
     * @param StructuredLogger              $logger         Application logger.
     * @param string                        $markerUrl      Absolute URL of the remote `VERSION` marker.
     * @param string                        $updateCommand  Copy-to-clipboard update command.
     * @param string                        $currentVersion Compiled version; overridable for tests.
     */
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly VersionMarkerFetcherInterface $fetcher,
        private readonly StructuredLogger $logger,
        private readonly string $markerUrl,
        private readonly string $updateCommand,
        private readonly string $currentVersion = Version::STRING,
    ) {
    }

    /**
     * Effective `updates.check_enabled` (override → config default → true).
     *
     * Fail-OPEN: an absent/unreadable config resolves to enabled, because the
     * failure mode of checking when you meant not to is a single HTTP GET a
     * day, while the failure mode of the inverse is an operator who never
     * learns a security release shipped.
     *
     * @return bool
     */
    public function isCheckEnabled(): bool
    {
        /** @var mixed $value */
        $value = $this->settings->getEffective(self::SETTING_CHECK_ENABLED);
        if ($value === null) {
            return true;
        }

        return (bool) $value;
    }

    /**
     * Persist the `updates.check_enabled` override.
     *
     * @param bool $enabled New value.
     *
     * @return void
     */
    public function setCheckEnabled(bool $enabled): void
    {
        $this->settings->set(self::SETTING_CHECK_ENABLED, $enabled, 'bool');
    }

    /**
     * Run one PERIODIC check: fetch the marker, compare, persist, then report.
     *
     * Non-blocking — the fetch is handed to {@see VersionMarkerFetcherInterface}
     * and `$onComplete` fires on the event loop once the response (or the
     * error) arrives. When the check is DISABLED nothing is fetched and nothing
     * is persisted; `$onComplete` still receives the current persisted status,
     * so a caller never has to special-case the toggle.
     *
     * @param callable(CoreUpdateStatus):void|null $onComplete Optional completion callback.
     *
     * @return void
     */
    public function check(?callable $onComplete = null): void
    {
        if (!$this->isCheckEnabled()) {
            $this->logger->debug('Updates: core update check is disabled, skipping fetch');
            $this->invokeCompletion($onComplete);
            return;
        }

        $this->dispatch($onComplete);
    }

    /**
     * Run one check NOW, regardless of the `updates.check_enabled` toggle.
     *
     * The toggle is the master switch for the PERIODIC poll (S74), which is
     * why the background worker goes through {@see check()}. An operator who
     * presses a button on the admin page is not the periodic poll: gating
     * their explicit action on a background-cadence switch would ship the
     * very dishonesty S273 exists to remove — a trigger that silently does
     * nothing. The dispatch shape is identical to `check()`: non-blocking,
     * event-loop completion, and every transport failure leaves the last
     * known version intact ({@see record()}).
     *
     * @param callable(CoreUpdateStatus):void|null $onComplete Optional completion callback.
     *
     * @return void
     */
    public function checkNow(?callable $onComplete = null): void
    {
        $this->dispatch($onComplete);
    }

    /**
     * Hand one fetch to the non-blocking transport and arm its completion slot.
     *
     * @param callable(CoreUpdateStatus):void|null $onComplete Optional completion callback.
     *
     * @return void
     */
    private function dispatch(?callable $onComplete): void
    {
        $dispatchId = ++$this->nextDispatchId;
        if ($onComplete !== null) {
            $this->pendingCompletions[$dispatchId] = $onComplete;
        }

        // ORDER MATTERS: the completion slot is armed BEFORE the fetch is
        // issued. A fetcher is free to call back synchronously (every test
        // double does, and a cached/failed-fast transport may too), in which
        // case record() -> complete() runs inside the call below — arming the
        // slot afterwards would silently drop the callback.
        try {
            $this->fetcher->fetch($this->markerUrl, function (?string $body, ?string $error) use ($dispatchId): void {
                $this->record($body, $error, $dispatchId);
            });
        } catch (Throwable $e) {
            // The fetcher broke its 'dispatches and calls back exactly once'
            // contract; its completion will never arrive, so disarm the slot
            // and let the caller see the throw unchanged (a transport that
            // throws synchronously is their error to handle, not a
            // completion to announce with a stale status).
            unset($this->pendingCompletions[$dispatchId]);
            throw $e;
        }
    }

    /**
     * Current status, assembled from persisted state. Performs NO network I/O,
     * which is what makes it safe to call from an HTTP handler.
     *
     * @return CoreUpdateStatus
     */
    public function status(): CoreUpdateStatus
    {
        $latest    = $this->readStateString(self::STATE_LATEST_VERSION);
        $checkedAt = $this->readStateInt(self::STATE_LAST_CHECKED_AT);
        $error     = $this->readStateString(self::STATE_LAST_ERROR);

        return new CoreUpdateStatus(
            $this->currentVersion,
            $latest,
            $latest !== null && self::isNewer($latest, $this->currentVersion),
            $this->isCheckEnabled(),
            $checkedAt,
            $error,
            $this->updateCommand,
        );
    }

    /**
     * Strict "is `$candidate` newer than `$current`" comparison.
     *
     * Both sides are normalised (trimmed, optional leading `v` removed) and
     * must match {@see self::MARKER_PATTERN}; anything else is NOT newer, so a
     * garbage marker can never raise a false "update available".
     *
     * @param string $candidate Remote marker version.
     * @param string $current   Compiled version.
     *
     * @return bool
     */
    public static function isNewer(string $candidate, string $current): bool
    {
        $left  = self::normalise($candidate);
        $right = self::normalise($current);
        if ($left === null || $right === null) {
            return false;
        }

        return version_compare($left, $right, '>');
    }

    /**
     * Validate + normalise a raw marker body into a bare semver string.
     *
     * @param string $raw Raw marker text (may carry a trailing newline / `v` prefix).
     *
     * @return string|null Normalised semver, or null when the input is not a version.
     */
    public static function normalise(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $matches = [];
        if (preg_match(self::MARKER_PATTERN, $trimmed, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * Persist the outcome of one completed fetch and fire that dispatch's
     * completion callback.
     *
     * @param string|null $body       Marker body when the fetch succeeded.
     * @param string|null $error      Error text when it did not.
     * @param int         $dispatchId The {@see dispatch()} whose callback (if
     *                                any) this completion belongs to.
     *
     * @return void
     */
    private function record(?string $body, ?string $error, int $dispatchId): void
    {
        $now = time();

        try {
            if ($error !== null) {
                $this->settings->set(self::STATE_LAST_ERROR, $error, 'string');
                $this->settings->set(self::STATE_LAST_CHECKED_AT, $now, 'int');
                $this->logger->warning('Updates: core update check failed', [
                    'url'   => $this->markerUrl,
                    'error' => $error,
                ]);
                $this->complete($dispatchId);
                return;
            }

            $latest = self::normalise((string) $body);
            if ($latest === null) {
                $message = 'update check: version marker is not a semver string';
                $this->settings->set(self::STATE_LAST_ERROR, $message, 'string');
                $this->settings->set(self::STATE_LAST_CHECKED_AT, $now, 'int');
                $this->logger->warning('Updates: core update check returned an unusable marker', [
                    'url' => $this->markerUrl,
                ]);
                $this->complete($dispatchId);
                return;
            }

            $this->settings->set(self::STATE_LATEST_VERSION, $latest, 'string');
            $this->settings->set(self::STATE_LAST_ERROR, '', 'string');
            $this->settings->set(self::STATE_LAST_CHECKED_AT, $now, 'int');

            $this->logger->info('Updates: core update check completed', [
                'current'          => $this->currentVersion,
                'latest'           => $latest,
                'update_available' => self::isNewer($latest, $this->currentVersion),
            ]);
        } catch (Throwable $e) {
            // A DB hiccup on a background poll must never escape into the timer.
            $this->logger->error('Updates: failed to persist core update check result', [
                'error' => $e->getMessage(),
            ]);
        }

        $this->complete($dispatchId);
    }

    /**
     * Fire (and clear) one dispatch's completion callback with a fresh status.
     *
     * Only the slot keyed by `$dispatchId` is removed, so a completion for
     * one dispatch never touches another in-flight dispatch's callback.
     *
     * @param int $dispatchId The {@see dispatch()} this completion belongs to.
     *
     * @return void
     */
    private function complete(int $dispatchId): void
    {
        $callback = $this->pendingCompletions[$dispatchId] ?? null;
        unset($this->pendingCompletions[$dispatchId]);
        $this->invokeCompletion($callback);
    }

    /**
     * Invoke a completion callback with a fresh status, if there is one.
     *
     * @param (callable(CoreUpdateStatus):void)|null $callback Callback to fire.
     *
     * @return void
     */
    private function invokeCompletion(?callable $callback): void
    {
        if ($callback === null) {
            return;
        }

        try {
            $callback($this->status());
        } catch (Throwable $e) {
            $this->logger->error('Updates: core update check completion callback failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Read a persisted string state row, or null when unset/blank.
     *
     * @param string $key Dotted state key.
     *
     * @return string|null
     */
    private function readStateString(string $key): ?string
    {
        $row = $this->settings->getOverride($key);
        if ($row === null) {
            return null;
        }

        /** @var mixed $value */
        $value = $row['value'];
        if (!is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }

    /**
     * Read a persisted integer state row, or null when unset/zero.
     *
     * @param string $key Dotted state key.
     *
     * @return int|null
     */
    private function readStateInt(string $key): ?int
    {
        $row = $this->settings->getOverride($key);
        if ($row === null) {
            return null;
        }

        /** @var mixed $value */
        $value = $row['value'];
        if (!is_int($value) || $value <= 0) {
            return null;
        }

        return $value;
    }
}
