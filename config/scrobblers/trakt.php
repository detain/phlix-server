<?php

declare(strict_types=1);

/**
 * Trakt.tv scrobbler plugin configuration.
 *
 * These are the *operator's* Trakt application credentials — every Phlix
 * install must register its own application at https://app.trakt.tv/settings/apps/api/new to obtain
 * a client_id and client_secret (Phlix cannot ship a shared one because each
 * Trakt app is bound to its owner and redirect URI). Per-user OAuth tokens are
 * stored separately (see {@see \Phlix\Server\Integrations\Trakt\TraktSettings}),
 * NOT here.
 *
 * Defaults pull from environment variables so secrets stay out of the repo —
 * mirroring config/lastfm.php. Set them in the service environment (systemd
 * unit / .env) and restart the server, or configure them in the admin
 * Settings page (stored in server_settings, which takes precedence).
 *
 * @since 0.14.0
 */

use Phlix\Common\Env\EnvConfig;

return [
    /**
     * Trakt application client ID. Required.
     * Set TRAKT_CLIENT_ID. Get yours at: https://app.trakt.tv/settings/apps/api/new
     */
    'client_id' => EnvConfig::text('TRAKT_CLIENT_ID', ''),

    /**
     * Trakt application client secret. Required.
     * Set TRAKT_CLIENT_SECRET. Get yours at: https://app.trakt.tv/settings/apps/api/new
     */
    'client_secret' => EnvConfig::text('TRAKT_CLIENT_SECRET', ''),

    /**
     * OAuth2 redirect URI. Must match exactly what is registered in your
     * Trakt app. Set TRAKT_REDIRECT_URI.
     */
    'redirect_uri' => EnvConfig::text('TRAKT_REDIRECT_URI', 'https://your-server.com/api/v1/oauth/trakt/callback'),

    // RETIRED (phlix-plugin-trakt::S-trakt-037, finding trakt-039): the
    // `sync_interval` key and the TRAKT_SYNC_INTERVAL environment variable are
    // removed. The key was an orphan — no consumer in phlix-server,
    // phlix-plugin-trakt or phlix-shared ever read it, so the knob shipped as
    // if live while the docblock promised a "min 5, max 1440" clamp that no
    // code applied. TRAKT_SYNC_INTERVAL left in the service environment is now
    // INERT: it is not read at all and nothing takes its place.
    //
    // The only Trakt sync cadence is the per-plugin setting
    // `plugins.settings_json.sync_interval_minutes` (default 30), armed in
    // phlix-plugin-trakt src/TraktPlugin.php::syncIntervalSeconds() — values
    // below 1 fall back to 30 and values above 10080 (7 days) are clamped,
    // both logged. The cadence is deliberately absent from this operator-config
    // surface: see SETTING_KEY_MAP in
    // src/Server/Integrations/Trakt/TraktOperatorConfig.php.

    /**
     * Token-at-rest encryption key for the OAuth tokens stored in
     * `plugins.settings_json` (M-4b, security audit 2026-09-30 — this key was
     * documented by TraktOAuthController and the cipher SSOT's
     * `SodiumTokenCipher::fromConfig()` (phlix-shared v0.60.0; the server's
     * duplicated copy was retired onto it in PLATE-12b)
     * since 0.14.0 but never read by ANY wiring, so tokens were always written
     * in plaintext). Accepts raw 32 bytes, 64-char hex, or base64 of 32 bytes.
     * Posture (S-server-metadata-25, findings -013/-043): an unusable or empty
     * value no longer degrades silently — fromConfig() warns exactly once per
     * worker that tokens are being stored in plaintext, and it can instead read
     * (or, on first use, atomically derive) a 0600 at-rest key file passed as
     * its optional $keyFile argument, preferring encryption-on over silence.
     * Stored `v1:` envelopes that fail authentication decrypt to null so the
     * affected rows are flagged for re-authorization — raw ciphertext never
     * leaves as a bearer token. Set TRAKT_TOKEN_ENCRYPTION_KEY to enable.
     */
    'token_encryption_key' => EnvConfig::text('TRAKT_TOKEN_ENCRYPTION_KEY', ''),
];
