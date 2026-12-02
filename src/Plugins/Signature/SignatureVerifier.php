<?php

/**
 * Phlix media server component: Signature.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\Signature;

use Phlix\Plugins\Manifest;

/**
 * Inspects the optional `signature` field of a {@see Manifest} — a
 * SELF-ASSERTED sha256 content digest over the plugin's `plugin.json`
 * bytes — and classifies whether it passes content-integrity and
 * operator-policy checks.
 *
 * **What this does NOT prove.** There is no keypair and no publisher
 * identity anywhere in this scheme: the plugin author computes the
 * digest over their own manifest, so producing a "matching signature"
 * requires no authority whatsoever. A digest match proves tamper
 * detection only — the `plugin.json` on disk is byte-identical to what
 * the manifest claims. Allowlist membership adds one honest tier: the
 * operator pinned this exact digest out-of-band, so swapping or
 * editing a vetted bundle after the fact is caught. It never
 * identifies WHO shipped the plugin. The real supply-chain anchor for
 * this estate is the catalog `artifactSha256` pin enforced at the
 * download layer (the SV-S1b/S2b guards), not this field. Renaming the
 * manifest key to `contentDigest` is held as a plugin-host wire
 * contract with the owner; until that lands the legacy field name
 * stays, and logs/errors must use honest words: a digest match is
 * never "verified" publisher trust.
 *
 * **Allowlist sourcing:** the container wiring builds this verifier
 * with the operator's configured allowlist via
 * {@see TrustedSignaturesConfig::fromEnv()} — the comma-separated
 * `PHLIX_PLUGINS_TRUSTED_SIGNATURES` and/or the JSON-array file at
 * `PHLIX_PLUGINS_TRUSTED_SIGNATURES_FILE`. When neither seam is
 * configured the
 * allowlist is empty, which preserves the legacy default: a self-
 * asserted digest that matches its own content is accepted (content-
 * integrity only — no trust claim) while
 * `PHLIX_PLUGINS_REQUIRE_SIGNATURE` stays false. Operators who want
 * pinned-digest-only
 * installs configure the list (and/or flip the require flag — with an
 * empty allowlist that rejects every signature, the explicit
 * pinned-digests-only opt-in below). Plugins without a
 * signature are accepted with a warning (the loader logs on the
 * `plugins` channel). Plugins WITH a signature must:
 *
 *  1. Pass a content-integrity check — the digest in `signature` is
 *     compared byte-for-byte against `hash_file('sha256', plugin.json)`.
 *     A mismatch ALWAYS returns `invalid`, regardless of allowlist
 *     contents, because it indicates the manifest on disk was tampered
 *     with after the declared digest was computed.
 *  2. If the operator configured a non-empty allowlist, the signature
 *     must also be on it; otherwise the verifier returns `invalid`.
 *  3. If the allowlist is empty and `requireSignature` is false, a
 *     content-matching signature is treated as `valid` — meaning the
 *     self-asserted digest matched its own content, nothing more.
 *  4. If `requireSignature` is true with an empty allowlist, every
 *     signature is rejected — the operator has explicitly opted into
 *     pinned-digests-only installs.
 *
 * Signatures are `sha256:<64-hex>` strings — the JSON Schema enforces
 * the format. The "content hash" we compare against is computed over
 * the bytes of `plugin.json` (the manifest bytes the author declared).
 *
 * @package Phlix\Plugins\Signature
 * @since 0.10.0
 */
class SignatureVerifier
{
    public const RESULT_VALID = 'valid';
    public const RESULT_INVALID = 'invalid';
    public const RESULT_UNSIGNED = 'unsigned';

    /**
     * Prefix expected on every signature value, e.g. `sha256:abc...`.
     */
    public const SIGNATURE_PREFIX = 'sha256:';

    /**
     * @param list<string> $trustedSignatures Operator-pinned `sha256:<hex>` content
     *                                        digests. Entries are content pins, not
     *                                        keys: membership proves the manifest
     *                                        bytes match what the operator recorded
     *                                        out-of-band, never publisher identity.
     * @param bool $requireSignature When true, unsigned plugins return RESULT_INVALID
     *                               and, with an empty allowlist, every signed plugin
     *                               returns INVALID too (pinned-digests-only posture:
     *                               nothing can pass when nothing is pinned).
     */
    public function __construct(
        private readonly array $trustedSignatures = [],
        private readonly bool $requireSignature = false,
    ) {
    }

    /**
     * Inspect the manifest's signature field and return one of:
     *
     *  - {@see self::RESULT_VALID}    — signature is well-formed, matches
     *    the sha256 of the on-disk `plugin.json`, AND (when the allowlist
     *    is non-empty) appears on it. This proves content integrity and
     *    policy conformance only: the digest is self-asserted, so a VALID
     *    result is never publisher-identity verification.
     *  - {@see self::RESULT_INVALID}  — manifest is signed but the digest
     *    does not match disk content, or the signature is not on the
     *    allowlist (when one is configured), or signing is required and
     *    the plugin is unsigned, or signing is required with an empty
     *    allowlist.
     *  - {@see self::RESULT_UNSIGNED} — manifest has no signature and the
     *    operator has not enabled `PHLIX_PLUGINS_REQUIRE_SIGNATURE`.
     *
     * @param Manifest $manifest  Parsed manifest.
     * @param string   $directory Absolute path to the staged plugin
     *                            (used to read `plugin.json` for the
     *                            content-hash comparison).
     *
     * @return string One of the RESULT_* constants.
     *
     * @since 0.10.0
     */
    public function verify(Manifest $manifest, string $directory): string
    {
        $signature = $manifest->signature;

        if ($signature === null || $signature === '') {
            return $this->requireSignature ? self::RESULT_INVALID : self::RESULT_UNSIGNED;
        }

        // Step 1: content-integrity check against the on-disk manifest.
        // A tampered plugin.json must always fail, regardless of
        // allowlist content; this is the protection the field is
        // supposed to give.
        $manifestPath = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'plugin.json';
        if (!is_file($manifestPath)) {
            // Without a manifest on disk we cannot prove integrity;
            // treat as invalid even if the allowlist would otherwise
            // accept the digest.
            return self::RESULT_INVALID;
        }

        $expectedHex = self::stripPrefix($signature);
        if ($expectedHex === null) {
            return self::RESULT_INVALID;
        }
        $actualHex = hash_file('sha256', $manifestPath);
        if (!is_string($actualHex) || !hash_equals($expectedHex, $actualHex)) {
            return self::RESULT_INVALID;
        }

        // Step 2: allowlist enforcement.
        if ($this->trustedSignatures === []) {
            // Empty allowlist + signature present + signature required => reject.
            // Empty allowlist + signature not required => optimistic accept once
            // content has matched.
            return $this->requireSignature ? self::RESULT_INVALID : self::RESULT_VALID;
        }

        // Digest matching is case-normalized on the hex half: an
        // allowlist entry typed in a different case than the manifest
        // emitted is still the same key. (`TrustedSignaturesConfig`
        // validates the canonical form; this stays defensive.)
        foreach ($this->trustedSignatures as $trusted) {
            if (is_string($trusted) && self::stripPrefix($trusted) === $expectedHex) {
                return self::RESULT_VALID;
            }
        }

        return self::RESULT_INVALID;
    }

    /**
     * Pull the hex digest off a `sha256:<hex>` signature string.
     * Returns null if the value is malformed.
     */
    private static function stripPrefix(string $signature): ?string
    {
        if (!str_starts_with($signature, self::SIGNATURE_PREFIX)) {
            return null;
        }
        $hex = substr($signature, strlen(self::SIGNATURE_PREFIX));
        if ($hex === '' || !preg_match('/^[0-9a-f]+$/i', $hex)) {
            return null;
        }
        return strtolower($hex);
    }
}
