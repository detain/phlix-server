<?php

/**
 * Phlix media server component: WebAuthn.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Auth\WebAuthn;

final class WebAuthnSettings
{
    /**
     * $GLOBALS key guarding the auth-069 fallback warning — one warning per
     * worker process. Public because it is the documented test seam: the
     * sibling latch idiom in {@see \Phlix\Auth\CookiePolicy} names its key so
     * a suite can re-arm the once-per-process warning per case.
     */
    public const RP_FALLBACK_WARN_LATCH = '__phlix_webauthn_rpid_fallback_warn';

    /**
     * @param string[] $allowedOrigins Exact origins a ceremony's clientDataJSON
     *                                 `origin` may carry (M-2b, security audit
     *                                 2026-09-29 — the verifier previously never
     *                                 checked origin at all). Empty list falls
     *                                 back to the single {@see $rpOrigin}, so
     *                                 every pre-existing construction site keeps
     *                                 its behaviour with zero changes.
     */
    public function __construct(
        public readonly string $rpId,
        public readonly string $rpName,
        public readonly string $rpOrigin,
        public readonly bool $attestationRequired = false,
        public readonly array $allowedOrigins = [],
    ) {
    }

    /**
     * The effective allowed-origin set: the explicit list when configured,
     * else the legacy single rpOrigin.
     *
     * @return string[]
     */
    public function effectiveOrigins(): array
    {
        return $this->allowedOrigins !== [] ? $this->allowedOrigins : [$this->rpOrigin];
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config): self
    {
        $rpOriginRaw = $config['rp_origin'] ?? null;
        // M-2b: `rp_origin` accepts a string (legacy shape, unchanged) or a
        // list of strings (multi-origin deployments: reverse-proxy alias, LAN
        // + WAN hostnames). The first entry doubles as the legacy rpOrigin.
        $origins = [];
        if (is_array($rpOriginRaw)) {
            foreach ($rpOriginRaw as $origin) {
                if (is_string($origin) && $origin !== '') {
                    $origins[] = $origin;
                }
            }
        } elseif (is_string($rpOriginRaw) && $rpOriginRaw !== '') {
            $origins = [$rpOriginRaw];
        }

        $rpId = is_string($config['rp_id'] ?? null) ? $config['rp_id'] : 'localhost';
        $rpOrigin = $origins !== [] ? $origins[0] : 'https://localhost';

        // auth-069: nothing about the fallback below changes — an unset
        // origin still resolves to the localhost pair. What changes is that a
        // production host running on it now says so out loud, once.
        if ($origins === []) {
            self::warnRpIdFallbackOnce($rpId, $rpOrigin);
        }

        return new self(
            rpId: $rpId,
            rpName: is_string($config['rp_name'] ?? null) ? $config['rp_name'] : 'Phlix Media Server',
            rpOrigin: $rpOrigin,
            attestationRequired: (bool) ($config['attestation_required'] ?? false),
            allowedOrigins: $origins,
        );
    }

    /**
     * One loud E_USER_WARNING per process when no `rp_origin` is configured
     * while PHLIX_ENV=production, naming the rpId/rpOrigin actually taken.
     *
     * The localhost default is a dev affordance. On a misconfigured
     * production host it is invisible: registration fails closed (no
     * authenticator will answer for `localhost` from a real origin), so the
     * user sees a broken device and the admin gets no signal at all.
     *
     * Prod-loud scope, the $GLOBALS latch and the trigger_error shape are all
     * CookiePolicy's SH-033 idiom — exact-'production' PHLIX_ENV, the same arm
     * as config/database.php's DB-credential guard — so dev boots stay silent
     * and a long-lived worker never spams its log. The fallback itself is
     * deliberately NOT blocked: this is a warning, not a gate.
     */
    private static function warnRpIdFallbackOnce(string $rpId, string $rpOrigin): void
    {
        if (getenv('PHLIX_ENV') !== 'production') {
            return;
        }

        if (isset($GLOBALS[self::RP_FALLBACK_WARN_LATCH])) {
            return;
        }

        $GLOBALS[self::RP_FALLBACK_WARN_LATCH] = true;

        trigger_error(
            'webauthn.rp_origin is unset — WebAuthn fell back to rpId "' . $rpId
            . '" / rpOrigin "' . $rpOrigin . '", which no authenticator will accept from a'
            . ' real production host: passkey registration fails closed and the operator sees'
            . ' nothing. Set webauthn.rp_id and webauthn.rp_origin (config/server.php) to the'
            . ' deployed hostname and its https origin.',
            E_USER_WARNING,
        );
    }

    /**
     * @return array<string, string|bool>
     */
    public function toArray(): array
    {
        return [
            'rp_id' => $this->rpId,
            'rp_name' => $this->rpName,
            'rp_origin' => $this->rpOrigin,
            'attestation_required' => $this->attestationRequired,
        ];
    }
}
