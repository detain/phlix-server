<?php

/**
 * Phlix media server component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers;

use Phlix\Auth\AuthMethodGuardCheckFailedException;
use Phlix\Auth\AuthMethodLockoutException;
use Phlix\Auth\AuthMethodPolicy;
use Phlix\Auth\AuthProviderBootstrapper;
use Phlix\Auth\AuthProviderRegistry;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Throwable;

/**
 * Admin API controller for managing external auth providers.
 *
 * Provides endpoints for listing registered providers, enabling/disabling them,
 * and retrieving their configuration JSON schema.
 *
 * @package Phlix\Server\Http\Controllers
 * @author Phlix Team
 * @version 1.0.0
 * @description Admin API for managing external authentication providers.
 *
 * @see AuthProviderRegistry Where providers are registered and stored.
 * @see AuthProviderBootstrapper Where enable-state is persisted + applied.
 *
 * Endpoints:
 * - GET    /api/v1/admin/auth-providers           — list all registered providers
 * - POST   /api/v1/admin/auth-providers/{name}/enable  — enable a provider
 * - POST   /api/v1/admin/auth-providers/{name}/disable — disable a provider
 * - GET    /api/v1/admin/auth-providers/{name}/config-schema — get provider's config schema
 */
final class AuthProviderController
{
    /**
     * M-SERVER-05 (S-server-http-15): the operator-facing `message` carried by
     * the 500 envelope this class emits. The guard-check arm used to answer
     * `'message' => $e->getMessage()` — a `AuthMethodGuardCheckFailedException`
     * wraps the store failure underneath (a re-thrown `PDOException` whose
     * message begins `'SQL:' . <the full statement>`), so that arm shipped the
     * whole statement onto the wire. The exception's class, message and origin
     * are logged server-side instead ({@see logFailure()}); the wire carries
     * this constant. The envelope SHAPE is unchanged
     * (`{success:false, error:<SH-042 copy>, message:<this constant>}`) and no
     * wire error codes are added — contract law. Mirrors the twin arm in
     * {@see \Phlix\Server\Http\Controllers\Admin\AdminSettingsController}.
     */
    // Concatenated to keep the PSR-12 warning-strict src gate happy; the
    // runtime value is one flat string.
    private const GENERIC_FAILURE_MESSAGE = 'An internal error occurred while handling the provider request. '
        . 'The details were logged server-side.';

    /** @var AuthProviderRegistry The provider registry. */
    private AuthProviderRegistry $registry;

    /** @var AuthProviderBootstrapper Persists enable-state and (de)registers providers. */
    private AuthProviderBootstrapper $bootstrapper;

    /**
     * F7 lock-out guard consulted by {@see self::disableProvider()} before the
     * persisted flag is turned off. Optional so hand-built call sites (unit
     * tests that only exercise list/enable/schema paths) keep working; the DI
     * binding names it explicitly — an unnamed policy would leave the
     * integrations-panel disable button as an unguarded write path, exactly
     * the hole this closes.
     *
     * @var AuthMethodPolicy|null
     */
    private ?AuthMethodPolicy $authPolicy;

    /**
     * @param AuthProviderRegistry     $registry     The auth provider registry.
     * @param AuthProviderBootstrapper $bootstrapper Enable-state store + (de)registration.
     * @param AuthMethodPolicy|null    $authPolicy   F7 R1/R2 transition guard.
     */
    public function __construct(
        AuthProviderRegistry $registry,
        AuthProviderBootstrapper $bootstrapper,
        ?AuthMethodPolicy $authPolicy = null,
    ) {
        $this->registry = $registry;
        $this->bootstrapper = $bootstrapper;
        $this->authPolicy = $authPolicy;
    }

    /**
     * List every toggleable auth provider with its badge signals (S252).
     *
     * Iterates {@see AuthProviderBootstrapper::TOGGLEABLE} — the fixed universe of
     * governable providers — NOT the registry's contents. A registered provider is
     * only ever one that is enabled AND configured, so iterating the registry made
     * `enabled: false` unrepresentable: a configured-but-disabled provider vanished
     * from the payload entirely, and the admin UI (S44-a, which reads `live`
     * strictly) could never render its Disabled state.
     *
     * Two independent signals per row, both real, never hardcoded:
     *  - `live`    — registered in THIS worker right now ({@see AuthProviderRegistry::hasProvider()}).
     *  - `enabled` — the persisted toggle flag ({@see AuthProviderBootstrapper::isEnabled()}).
     *
     * The legacy `supports_authentication` key keeps its exact old value: it was a
     * `method_exists()` probe over the registry, and every registry member is a
     * {@see \Phlix\Shared\Auth\ProviderInterface}, which DECLARES
     * `supportsAuthentication()` — so the probe was tautologically true for every
     * listed row and no row existed otherwise. `live` is therefore the honest,
     * equivalent encoding (true ⇔ a registered provider answers the call).
     *
     * @param Request $request
     * @param array<string, string> $params
     * @return Response
     */
    public function listProviders(Request $request, array $params): Response
    {
        $list = [];

        foreach (AuthProviderBootstrapper::TOGGLEABLE as $name) {
            $live = $this->registry->hasProvider($name);

            $list[] = [
                'name' => $name,
                'supports_authentication' => $live,
                'live' => $live,
                'enabled' => $this->bootstrapper->isEnabled($name),
            ];
        }

        return (new Response())->json(['providers' => $list]);
    }

    /**
     * Enable an auth provider.
     *
     * Persists `auth.<name>.enabled = true` via {@see AuthProviderBootstrapper}
     * and registers the provider into the current worker's registry so the login
     * flow is live (the boot step re-registers it in every other worker on its
     * next start/reload). A provider that is not yet configured (no saved
     * settings) cannot be brought live, so enabling it is rejected with a clear
     * message rather than reporting a false "enabled" state.
     *
     * No F7 guard, no B2 transaction — deliberately: enabling a method is
     * MONOTONE-SAFE for lock-out. It can only ever ADD a sign-in factor, so
     * no concurrent writer can turn this direction into an all-off landing
     * (R1 stays satisfied) or strip anybody a factor (R2 unaffected). The
     * flag write is a single idempotent upsert; wrapping it in the
     * five-key FOR UPDATE protocol would only widen the lock window the
     * disable path needs, for zero safety. Pinned as a zero-transaction
     * absence assertion in
     * tests/Unit/Server/Http/Controllers/Admin/AdminSettingsProviderLockParityTest.php.
     *
     * @param Request $request
     * @param array<string, string> $params Must contain 'name'.
     * @return Response
     */
    public function enableProvider(Request $request, array $params): Response
    {
        $name = strtolower($params['name'] ?? '');

        if (!$this->bootstrapper->isToggleable($name)) {
            return $this->unknownProvider($name);
        }

        if (!$this->bootstrapper->isConfigured($name)) {
            // S-server-http-15 (phlix-server-http-017): human label in `error`,
            // machine token in `code` — the bare `not_configured` snake token
            // was the only thing a client could key on; the registry already
            // declares provider.not_configured, so the code channel is a pure
            // addition (no new wire code, contract law).
            return (new Response())->error(
                409,
                'provider.not_configured',
                'Provider is not configured',
                [
                    'name' => $name,
                    'message' => "Configure the '{$name}' provider before enabling it.",
                ]
            );
        }

        $live = $this->bootstrapper->enable($name);

        return (new Response())->json([
            'name' => $name,
            'enabled' => true,
            'live' => $live,
            'message' => "Provider '{$name}' is now enabled.",
        ]);
    }

    /**
     * Disable an auth provider.
     *
     * Persists `auth.<name>.enabled = false` and removes it from the current
     * worker's registry. Other workers stop offering it on their next boot pass.
     *
     * F7: the write goes through {@see AuthMethodPolicy::assertSafeTransition()}
     * first — a provider that is some active administrator's ONLY usable factor
     * cannot be disabled here (R2-bis), and this route can never be the write
     * that empties the last enabled method (R1). A refused transition persists
     * NOTHING and answers 422 with the machine reason; the integrations panel
     * keeps its Enabled state untouched. With no policy wired (hand-built test
     * controllers) the guard is inert, which is why the DI binding names it.
     *
     * B2 provider parity (closes the review's provider×admin interleave
     * residual): guard AND flag write now run inside ONE
     * {@see AuthMethodPolicy::guardAndPersist()} transaction — BEGIN →
     * `FOR UPDATE` over the same five canonical toggle keys in the same
     * canonical order as the admin settings PUT → guard re-read against the
     * LOCKED latest-committed state → {@see AuthProviderBootstrapper::disable()}
     * → COMMIT; any rejection ROLLBACKs and answers the byte-identical
     * 422/500 envelopes. Because both surfaces lock the IDENTICAL key set in
     * the IDENTICAL order (universal overlap), concurrent admin∥provider
     * writers fully serialize — neither can certify against a snapshot the
     * other is about to invalidate, and the all-off landing is unreachable
     * through EITHER API. The registry mutation inside disable() is
     * process-local memory and intentionally outside rollback: a failed
     * commit un-persists nothing the registry kept, and the request-path
     * self-heal ({@see AuthProviderBootstrapper::ensureProviderRegistered()})
     * re-reconciles every worker to the persisted flag anyway.
     *
     * @param Request $request
     * @param array<string, string> $params Must contain 'name'.
     * @return Response
     */
    public function disableProvider(Request $request, array $params): Response
    {
        $name = strtolower($params['name'] ?? '');

        if (!$this->bootstrapper->isToggleable($name)) {
            return $this->unknownProvider($name);
        }

        if ($this->authPolicy === null) {
            // Hand-built legacy/test construction without the guard: exactly
            // the old unguarded route (the DI binding names the policy, so
            // production never lands here — pinned by the wiring guard).
            $this->bootstrapper->disable($name);
        } else {
            try {
                $this->authPolicy->guardAndPersist(
                    [$name => false],
                    function () use ($name): void {
                        $this->bootstrapper->disable($name);
                    },
                );
            } catch (AuthMethodLockoutException $e) {
                return (new Response())->status(422)->json([
                    'success' => false,
                    'error' => 'Validation failed',
                    'errors' => [AuthProviderBootstrapper::flagKey($name) => $e->publicMessage()],
                    'reason' => $e->reason(),
                    'message' => $e->publicMessage(),
                ]);
            } catch (AuthMethodGuardCheckFailedException $e) {
                // Fail closed: an unreadable/broken policy must not wave an
                // unvalidated disable through. Persist-phase and
                // transaction-infrastructure failures deliberately do NOT
                // arrive here — the protocol re-raises those unwrapped after
                // rollback, exactly as a throwing disable() escaped the old
                // pre-write try, keeping the dispatcher 500 shape unchanged.
                //
                // S-server-http-15 (phlix-server-http-019): the detail is
                // logged server-side, never echoed on the wire; the `error`
                // copy is byte-identical (SH-042 operator contract), the
                // `message` now carries the generic constant.
                self::logFailure('Provider disable safety check failed', $e);

                return (new Response())->status(500)->json([
                    'success' => false,
                    // SH-042: same operator-facing copy as the admin settings
                    // surface (byte-identical across both controllers).
                    'error' => 'Sign-in-method safety check could not run — no change was saved.'
                        . ' Restore the database connection and retry.',
                    'message' => self::GENERIC_FAILURE_MESSAGE,
                ]);
            }
        }

        return (new Response())->json([
            'name' => $name,
            'enabled' => false,
            'message' => "Provider '{$name}' is now disabled.",
        ]);
    }

    /**
     * 404 for a provider name that is not one of the toggleable built-ins.
     *
     * @param string $name The requested provider name, echoed back for the UI.
     */
    private function unknownProvider(string $name): Response
    {
        // S-server-http-15 (phlix-server-http-017): `unknown_provider` snake
        // token → human label + provider.unknown code (registry-declared).
        return (new Response())->error(
            404,
            'provider.unknown',
            'Unknown auth provider',
            [
                'name' => $name,
                'message' => "No toggleable auth provider named '{$name}'. "
                    . 'Toggleable providers: ' . implode(', ', AuthProviderBootstrapper::TOGGLEABLE) . '.',
            ]
        );
    }

    /**
     * Get the configuration JSON schema for a provider.
     *
     * @param Request $request
     * @param array<string, string> $params Must contain 'name'.
     * @return Response
     */
    public function getConfigSchema(Request $request, array $params): Response
    {
        $name = $params['name'] ?? '';

        if (!$this->registry->hasProvider($name)) {
            // S-server-http-15 (phlix-server-http-017): `provider_not_found`
            // snake token → human label + provider.not_found code.
            return (new Response())->error(
                404,
                'provider.not_found',
                'Auth provider not found',
                ['message' => "No auth provider registered with name '{$name}'."]
            );
        }

        $provider = $this->registry->getProvider($name);

        $schema = [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'title' => ucfirst($name) . ' Provider Configuration',
            'description' => "Configuration options for the {$provider->name()} auth provider.",
            'type' => 'object',
            'properties' => [
                'enabled' => [
                    'type' => 'boolean',
                    'description' => 'Whether this provider is enabled.',
                ],
            ],
            'required' => [],
        ];

        return (new Response())->json(['schema' => $schema]);
    }

    /**
     * Log a caught 500-path failure server-side, M-SERVER-05.
     *
     * The wire envelope carries {@see self::GENERIC_FAILURE_MESSAGE}; the
     * exception's class, message, file and line go to the `http` log channel
     * — the same seam and channel the admin-settings twin uses
     * ({@see \Phlix\Server\Http\Controllers\Admin\AdminSettingsController::logFailure()}).
     * Detail NEVER returns on the response: the wrapped store failure is a
     * `PDOException` whose message embeds the full SQL statement
     * ({@see \Phlix\Common\Database\PhlixMySQLConnection::query()}).
     *
     * @param array<string, mixed> $context Extra key/value pairs to log.
     */
    private static function logFailure(string $event, Throwable $e, array $context = []): void
    {
        LoggerFactory::get(LogChannels::HTTP)->error($event, $context + [
            'exception' => $e::class,
            'message'   => $e->getMessage(),
            'file'      => $e->getFile(),
            'line'      => $e->getLine(),
        ]);
    }
}
