<?php

/**
 * Phlix media server component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub;

use Phlix\Common\Env\EnvConfig;
use Psr\Log\LoggerInterface;

/**
 * The cross-knob check for the two hub TLS opt-out knobs
 * (phlix-server-devices-053).
 *
 * Pairing (`PHLIX_HUB_PAIRING_REQUIRE_TLS`, read at
 * `HubClient::requireTlsForPairing()`) and the JWKS trust anchor
 * (`PHLIX_HUB_JWKS_REQUIRE_TLS`, read at `HubJwtValidator::fetchHubJwks()`)
 * are two mirrors of ONE operator decision: may this server talk to its hub
 * over http:// at all. Both default ON, so the shipped posture is symmetric
 * and silent — but the knobs are independent, and an operator who spells a
 * false word on one leg gets a split pairing: the claim/enrollment exchange
 * runs in the clear while the signing keys still fail closed, or the reverse.
 * Each gate only ever named its own knob, so the split was invisible.
 *
 * This is the single place that reads the pair together. It changes no
 * verdict — every gate keeps its own throw/warn/proceed behaviour — it adds
 * ONE warning line, once per worker process, naming which leg is opted out
 * and which still fails closed.
 *
 * @package Phlix\Hub
 * @since 1.2.4
 */
final class HubTlsPosture
{
    /** Knob gating the pairing/claim leg (read by {@see HubClient}). */
    public const PAIRING_KNOB = 'PHLIX_HUB_PAIRING_REQUIRE_TLS';

    /** Knob gating the JWKS trust-anchor leg (read by {@see HubJwtValidator}). */
    public const JWKS_KNOB = 'PHLIX_HUB_JWKS_REQUIRE_TLS';

    /**
     * $GLOBALS key guarding the split-posture warning — one line per worker
     * process. Public because it is the documented test seam (the same idiom
     * as CookiePolicy's SH-033 latch and
     * `WebAuthnSettings::RP_FALLBACK_WARN_LATCH`): a suite re-arms the
     * once-per-process warning for a case by unsetting this key.
     */
    public const SPLIT_WARN_LATCH = '__phlix_hub_tls_optout_split_warn';

    /**
     * The two knob answers, each read exactly once: true means the leg still
     * requires TLS (the shipped default).
     *
     * One read per knob is load-bearing: {@see EnvConfig::boolOptOut()} emits
     * its own junk-word warning on every read, so a posture check must not
     * multiply the reads.
     *
     * @return array{pairing: bool, jwks: bool}
     */
    public static function posture(): array
    {
        return [
            'pairing' => EnvConfig::boolOptOut(self::PAIRING_KNOB),
            'jwks' => EnvConfig::boolOptOut(self::JWKS_KNOB),
        ];
    }

    /**
     * The single warning line naming the split pairing, or null when the two
     * legs answer the same way — both required (the default) or both opted
     * out, which is a deliberate whole-link choice rather than a split.
     *
     * @param array{pairing: bool, jwks: bool}|null $posture Read here when null.
     */
    public static function splitWarning(?array $posture = null): ?string
    {
        $posture ??= self::posture();

        if ($posture['pairing'] === $posture['jwks']) {
            return null;
        }

        $jwksIsTheQuietLeg = $posture['pairing'];

        return sprintf(
            'Hub TLS opt-out is split across one pairing: %s is opted out, so the %s leg may run over'
            . ' http://, while %s still fails closed, so the %s leg is refused — the two knobs govern'
            . ' two legs of the SAME hub link; set them together or leave both at their default.',
            $jwksIsTheQuietLeg ? self::JWKS_KNOB : self::PAIRING_KNOB,
            $jwksIsTheQuietLeg ? 'JWKS trust-anchor' : 'pairing/claim',
            $jwksIsTheQuietLeg ? self::PAIRING_KNOB : self::JWKS_KNOB,
            $jwksIsTheQuietLeg ? 'pairing/claim' : 'JWKS trust-anchor',
        );
    }

    /**
     * Log the split-posture line through $logger at most once per process.
     *
     * Both hub TLS gates call this, so whichever leg the operator exercises
     * first surfaces the split. Nothing here decides anything: the caller
     * keeps its own verdict and its own per-leg warning.
     */
    public static function warnIfSplit(LoggerInterface $logger): void
    {
        if (isset($GLOBALS[self::SPLIT_WARN_LATCH])) {
            return;
        }

        $posture = self::posture();
        $line = self::splitWarning($posture);

        if ($line === null) {
            return;
        }

        $GLOBALS[self::SPLIT_WARN_LATCH] = true;

        $logger->warning($line, [
            'pairing_require_tls' => $posture['pairing'],
            'jwks_require_tls' => $posture['jwks'],
        ]);
    }
}
