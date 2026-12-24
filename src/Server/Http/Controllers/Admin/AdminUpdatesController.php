<?php

/**
 * Phlix media server component: Admin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers\Admin;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Server\Http\Controllers\ControllerCopy;
use Phlix\Server\Http\Middleware\AdminMiddleware;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Phlix\Server\Updates\CoreUpdateCheckService;
use Throwable;

/**
 * Core update-check admin API (S74 / updates.md #48).
 *
 * `GET /api/v1/admin/updates/status`    — current version, latest known
 * version, whether an update is available, when the last check ran, and the
 * copy-to-clipboard update command.
 *
 * `PUT /api/v1/admin/updates/settings`  — persist the `updates.check_enabled`
 * toggle. Body: `{"checkEnabled": bool}`.
 *
 * `POST /api/v1/admin/updates/check`    — trigger one check NOW (S273). The
 * fetch is dispatched on the event loop and the handler answers `202` without
 * waiting for it.
 *
 * ## Three properties this controller must keep
 *
 * 1. **No outbound I/O is ever awaited.** `status()` and `updateSettings()`
 *    read persisted state only ({@see CoreUpdateCheckService::status()}).
 *    `check()` (S273) DISPATHES the marker fetch through the non-blocking
 *    {@see \Phlix\Server\Updates\VersionMarkerFetcherInterface} and answers
 *    immediately; the result lands on the event loop and refreshes the
 *    persisted status. An HTTP handler in a resident-memory Workerman process
 *    must never wait on a third-party host.
 * 2. **No apply action.** There is deliberately no `POST .../apply`: the server
 *    never runs git/composer/systemctl. `updateCommand` in the status payload is
 *    a string for the operator to paste into a root shell.
 * 3. **Its own admin gate.** The route group in
 *    {@see \Phlix\Server\Http\Routes\AdminRoutes::register()} already carries
 *    {@see AdminMiddleware}, but a controller that mutates configuration must
 *    not depend on a route table staying correct — mirrors
 *    {@see \Phlix\Server\Http\Controllers\Webhooks\WebhookAdminController}.
 *
 * @package Phlix\Server\Http\Controllers\Admin
 * @since   S74 (core update check)
 */
final class AdminUpdatesController
{
    /**
     * S273 lane survival token — code-resident by design (S-http-003).
     *
     * This constant is the token's single home and the wire never carries it:
     * the 503 dispatch-failure arm below speaks
     * {@see ControllerCopy::UPDATE_CHECK_DISPATCH_FAILED} instead. The suite
     * pins the token's shape and greps this source file for the literal,
     * mirroring {@see \Phlix\Server\Http\Controllers\Auth\QuickConnectController}'s
     * survival discipline — the string exists exactly once in the tree and
     * greps pin the wiring, not a comment.
     */
    public const SURVIVAL_TOKEN = 'S273CHECKX6P5';

    /**
     * SH-003 (M-SERVER-05 idiom): the operator-facing `message` carried by the
     * 503 dispatch-failure envelope of {@see check()}. The thrown transport
     * text is system copy; it is logged server-side ({@see logFailure()}) and
     * the wire carries this constant. The `error` field speaks
     * {@see ControllerCopy::UPDATE_CHECK_DISPATCH_FAILED} — S-http-003 retired
     * the survival token from the wire — and the envelope SHAPE is unchanged;
     * no wire error codes are added — contract law.
     */
    // Concatenated to keep the PSR-12 warning-strict src gate happy; the
    // runtime value is one flat string (pinned verbatim by the law test).
    private const GENERIC_FAILURE_MESSAGE = 'An internal error occurred while dispatching '
        . 'the core update check. The details were logged server-side.';

    /**
     * Both parameters are REQUIRED and neither carries a default.
     *
     * PHP-DI's `autowire()` SILENTLY SKIPS optional constructor parameters, so a
     * `?AdminMiddleware $adminMiddleware = null` would resolve to `null` in
     * production and the in-handler gate below would be permanently dead while
     * every unit test that passes one explicitly stayed green. That failure mode
     * has already shipped in this repo more than once (`BackupManager`'s
     * `auditLogger`, `AdminUserController`'s `authManager`).
     *
     * @param CoreUpdateCheckService $updates         Update-check service.
     * @param AdminMiddleware        $adminMiddleware Admin gate (defence in depth).
     */
    public function __construct(
        private readonly CoreUpdateCheckService $updates,
        private readonly AdminMiddleware $adminMiddleware,
    ) {
    }

    /**
     * `GET /api/v1/admin/updates/status` — report the last known update state.
     *
     * Status codes: 200 ok · 401 unauthenticated · 403 not admin.
     *
     * @param Request               $request Inbound request.
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response
     */
    public function status(Request $request, array $params = []): Response
    {
        $denied = $this->requireAdmin($request);
        if ($denied !== null) {
            return $denied;
        }

        return (new Response())->json([
            'success' => true,
            'data'    => $this->updates->status()->toArray(),
        ]);
    }

    /**
     * `PUT /api/v1/admin/updates/settings` — persist the check toggle.
     *
     * Body: `{"checkEnabled": bool}`. The response echoes the re-resolved status
     * so the admin UI can repaint without a follow-up GET.
     *
     * Status codes: 200 ok · 400 invalid payload · 401 unauthenticated ·
     * 403 not admin.
     *
     * @param Request               $request Inbound request.
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response
     */
    public function updateSettings(Request $request, array $params = []): Response
    {
        $denied = $this->requireAdmin($request);
        if ($denied !== null) {
            return $denied;
        }

        $body = $request->body;
        if (!array_key_exists('checkEnabled', $body)) {
            return (new Response())->status(400)->json([
                'success' => false,
                'error'   => 'Invalid payload',
                'code'    => 'invalid_payload',
                'message' => 'Body must contain a boolean "checkEnabled".',
            ]);
        }

        /** @var mixed $value */
        $value = $body['checkEnabled'];
        if (!is_bool($value)) {
            // Deliberately NOT coerced. `"false"`, `0` and `[]` are all truthy
            // or falsy in ways a caller did not mean, and this toggle decides
            // whether a server ever learns about a security release.
            return (new Response())->status(400)->json([
                'success' => false,
                'error'   => 'Validation failed',
                'code'    => 'invalid_payload',
                'errors'  => [
                    'checkEnabled' => sprintf('Expected type bool, got %s.', gettype($value)),
                ],
            ]);
        }

        $this->updates->setCheckEnabled($value);

        return (new Response())->json([
            'success' => true,
            'message' => 'Settings updated.',
            'data'    => $this->updates->status()->toArray(),
        ]);
    }

    /**
     * `POST /api/v1/admin/updates/check` — trigger one update check NOW (S273).
     *
     * The fetch is DISPATCHED on the event loop ({@see
     * CoreUpdateCheckService::checkNow()}) and this handler answers `202`
     * without waiting — a resident HTTP worker must never block on a
     * third-party host. The transport carries its own explicit socket timeout
     * (`updates.timeout_seconds`, default 10 s), and every failure path leaves
     * the previously cached status INTACT rather than blanking it; the failure
     * text is surfaced through `GET .../status` beside the surviving version.
     *
     * Unlike the periodic poll, this trigger ignores the
     * `updates.check_enabled` toggle: that switch governs the background
     * cadence, not an operator standing in front of the button.
     *
     * `data` is the persisted status as seen at response time. A
     * synchronously-completing transport (every test double, and any transport
     * that fails fast) has already refreshed it by then; with the real
     * event-loop transport it is the last known state, and clients re-read
     * `GET .../status` moments later to observe the outcome.
     *
     * Status codes: 202 accepted · 401 unauthenticated · 403 not admin ·
     * 503 dispatch failed.
     *
     * @param Request               $request Inbound request.
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response
     */
    public function check(Request $request, array $params = []): Response
    {
        $denied = $this->requireAdmin($request);
        if ($denied !== null) {
            return $denied;
        }

        try {
            $this->updates->checkNow();
        } catch (Throwable $e) {
            // The production transport funnels every failure into its callback
            // and never throws, but a synchronous throw must not become an
            // unhandled 500 inside the resident worker. Nothing was persisted
            // on this path — the prior cached status is untouched by
            // construction, which is the same guarantee the AC demands of a
            // transport FAILURE; a dispatch that never happened cannot blank
            // what a later transport error might.
            self::logFailure('Core update check dispatch failed', $e);

            return (new Response())->status(503)->json([
                'success' => false,
                'error'   => ControllerCopy::UPDATE_CHECK_DISPATCH_FAILED,
                'code'    => 'update_check_dispatch_failed',
                'message' => self::GENERIC_FAILURE_MESSAGE,
            ]);
        }

        return (new Response())->status(202)->json([
            'success' => true,
            'message' => 'Update check dispatched.',
            'data'    => $this->updates->status()->toArray(),
        ]);
    }

    /**
     * SH-003: full exception detail goes to the HTTP log channel, never to the
     * wire. Mirrors AdminSettingsController::logFailure() (M-SERVER-05).
     *
     * @param string    $event Log event label (the per-arm copy).
     * @param Throwable $e     The caught failure.
     */
    private static function logFailure(string $event, Throwable $e): void
    {
        LoggerFactory::get(LogChannels::HTTP)->error($event, [
            'exception' => $e::class,
            'message'   => $e->getMessage(),
            'file'      => $e->getFile(),
            'line'      => $e->getLine(),
        ]);
    }

    /**
     * Defence-in-depth admin gate.
     *
     * @param Request $request Inbound request.
     *
     * @return Response|null Denial response, or null when the caller is an admin.
     */
    private function requireAdmin(Request $request): ?Response
    {
        $userId = $request->userId;
        if ($userId === null || $userId === '') {
            return (new Response())->status(401)->json([
                'success' => false,
                'error'   => ControllerCopy::UNAUTHENTICATED_LABEL,
                'code'    => 'auth.required',
            ]);
        }

        $status = $this->adminMiddleware->checkAccess($request);
        if ($status === null) {
            return null;
        }

        return (new Response())->status($status)->json([
            'success' => false,
            'error'   => $status === 401 ? ControllerCopy::UNAUTHENTICATED_LABEL : 'Forbidden',
            'code'    => $status === 401 ? 'auth.required' : 'auth.not_admin',
        ]);
    }
}
