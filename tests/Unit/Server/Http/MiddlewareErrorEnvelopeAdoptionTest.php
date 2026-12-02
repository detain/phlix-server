<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http;

use Phlix\Auth\SignedUrl;
use Phlix\Server\Http\Middleware\SignedUrlMiddleware;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Phlix\Stats\ClientHeartbeatStoreInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Wave-5 SRV-ENVELOPES-B3 (refactor-1119): byte-identity corpus for the
 * inline `{error, code}` wire sites of the middleware/QuickConnect cohort
 * adopted onto {@see Response::error()} — batch-1's {@see
 * InlineErrorEnvelopeAdoptionTest} doctrine applied to the code-carrying
 * shapes its register left for a later batch (skip rows QuickConnect
 * :248/:289/:292 + SignedUrlMiddleware :145/:150, extended to the whole
 * disjoint middleware/QuickConnect census once re-derived live).
 *
 * Every expected string below was captured from the LEGACY render chain
 * `(new Response())->status(N)->json(['error' => X, 'code' => Y])` at the
 * pristine base commit (a3330d5b) — the full capture, headers included,
 * lives at /tmp/opencode/refactor-exec-1119/gates/ENVEL3-legacy-bytes-base.txt.
 * These strings are TODAY'S wire bytes as the specification:
 * Response::error() renders `['error' => $message, 'code' => $code] + $extra`
 * through the very same json() chain, and the left-biased union keeps
 * `error` before `code`, so the conversion moves no bytes. If a row ever
 * reddens, the seam moved, not the pin (ceiling-silence law).
 *
 * The two dynamic-feed shapes (QuickConnect token(): the
 * PasswordChangeRequiredException catch; CastingEnabledMiddleware:
 * ucfirst($protocol)) are pinned with representative sample values —
 * structural equality of the two render forms; their live behavior stays
 * covered by the exception- and protocol-level suites that already exist.
 * The telemetry limit copy re-derives its message from the same PUBLIC
 * interface constants the legacy lines fed the concatenation, while the
 * golden body freezes the resolved integers: a constant bump must redden
 * both halves together, loudly, and the wire bytes stay the law.
 *
 * Adoption-state census (which files no longer hand-roll these chains)
 * lives in {@see InlineErrorEnvelopeExtinctionTest}.
 */
final class MiddlewareErrorEnvelopeAdoptionTest extends TestCase
{
    /**
     * @return array<string, array{0: int, 1: string, 2: string, 3: string}>
     */
    public static function legacyEnvelopeCorpus(): array
    {
        return [
            'qc_401_unauthorized' => [
                401, 'unauthorized', 'Unauthorized',
                "{\"error\":\"Unauthorized\",\"code\":\"unauthorized\"}",
            ],
            'qc_400_approve_secret_required' => [
                400, 'invalid_request', 'Pairing secret is required',
                "{\"error\":\"Pairing secret is required\",\"code\":\"invalid_request\"}",
            ],
            'qc_400_token_secret_required' => [
                400, 'invalid_request', 'Pairing secret is required',
                "{\"error\":\"Pairing secret is required\",\"code\":\"invalid_request\"}",
            ],
            'qc_403_invalid_secret' => [
                403, 'invalid_secret', 'Invalid pairing secret',
                "{\"error\":\"Invalid pairing secret\",\"code\":\"invalid_secret\"}",
            ],
            'qc_409_not_pending' => [
                409, 'pairing_not_pending', 'Pairing is not pending',
                "{\"error\":\"Pairing is not pending\",\"code\":\"pairing_not_pending\"}",
            ],
            'qc_403_dynamic_exception_sample' => [
                403, 'auth.password_change_required', 'Password change required',
                "{\"error\":\"Password change required\",\"code\":\"auth.password_change_required\"}",
            ],
            'qc_400_consent_required' => [
                400, 'consent_required', 'Telemetry requires explicit opt-in consent',
                "{\"error\":\"Telemetry requires explicit opt-in consent\",\"code\":\"consent_required\"}",
            ],
            'qc_400_instance_id_shape' => [
                400, 'invalid_payload',
                'Instance ID must be an opaque ID of 8-64 [A-Za-z0-9._-] characters',
                "{\"error\":\"Instance ID must be an opaque ID of 8-64 [A-Za-z0-9._-] characters\",\"code\":\"invalid_payload\"}",
            ],
            'qc_400_version_concat' => [
                400, 'invalid_payload',
                'Version is required (max ' . ClientHeartbeatStoreInterface::MAX_VERSION_LENGTH . ' characters)',
                "{\"error\":\"Version is required (max 32 characters)\",\"code\":\"invalid_payload\"}",
            ],
            'qc_400_client_type_concat' => [
                400, 'invalid_payload',
                'Client type is required (max ' . ClientHeartbeatStoreInterface::MAX_CLIENT_TYPE_LENGTH . ' characters)',
                "{\"error\":\"Client type is required (max 32 characters)\",\"code\":\"invalid_payload\"}",
            ],
            'qc_400_build_token_concat' => [
                400, 'invalid_payload',
                'Build token must be text of at most ' . ClientHeartbeatStoreInterface::MAX_BUILD_TOKEN_LENGTH . ' characters',
                "{\"error\":\"Build token must be text of at most 64 characters\",\"code\":\"invalid_payload\"}",
            ],
            'qc_404_pairing_not_found' => [
                404, 'pairing_not_found', 'Pairing not found',
                "{\"error\":\"Pairing not found\",\"code\":\"pairing_not_found\"}",
            ],
            'qc_403_pairing_without_profile' => [
                403, 'profile.not_found',
                'This pairing was approved without a profile. Approve it again from a session with a profile.',
                "{\"error\":\"This pairing was approved without a profile. Approve it again from a session with a profile.\",\"code\":\"profile.not_found\"}",
            ],
            'qc_403_profile_no_longer_owned' => [
                403, 'profile.not_found',
                'The profile this pairing was approved for is no longer available. Approve the pairing again.',
                "{\"error\":\"The profile this pairing was approved for is no longer available. Approve the pairing again.\",\"code\":\"profile.not_found\"}",
            ],
            'qc_503_storage_unavailable' => [
                503, 'storage_unavailable', 'Quick-connect storage is not available on this server',
                "{\"error\":\"Quick-connect storage is not available on this server\",\"code\":\"storage_unavailable\"}",
            ],
            'signed_401_auth_required' => [
                401, 'auth.required', 'Unauthorized',
                "{\"error\":\"Unauthorized\",\"code\":\"auth.required\"}",
            ],
            'admin_401_auth_required' => [
                401, 'auth.required', 'Unauthorized',
                "{\"error\":\"Unauthorized\",\"code\":\"auth.required\"}",
            ],
            'admin_403_not_admin' => [
                403, 'auth.not_admin', 'Forbidden',
                "{\"error\":\"Forbidden\",\"code\":\"auth.not_admin\"}",
            ],
            'dlna_403_forbidden' => [
                403, 'dlna.forbidden', 'DLNA access is not permitted from this network address',
                "{\"error\":\"DLNA access is not permitted from this network address\",\"code\":\"dlna.forbidden\"}",
            ],
            'authmw_401_auth_required' => [
                401, 'auth.required', 'Unauthorized',
                "{\"error\":\"Unauthorized\",\"code\":\"auth.required\"}",
            ],
            'casting_404_disabled_sample' => [
                404, 'casting.disabled', 'Rtsp casting is disabled on this server.',
                "{\"error\":\"Rtsp casting is disabled on this server.\",\"code\":\"casting.disabled\"}",
            ],
        ];
    }

    #[DataProvider('legacyEnvelopeCorpus')]
    public function test_seam_renders_pristine_legacy_bytes(
        int $status,
        string $code,
        string $message,
        string $legacyBody
    ): void {
        $response = (new Response())->error($status, $code, $message);

        $this->assertSame($status, $response->statusCode, "status moved for {$code}");
        $this->assertSame($legacyBody, $response->body, "body bytes moved for {$code}");
        $this->assertSame(
            ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
            $response->headers,
            "header map moved for {$code} (json() seeds Content-Type then Cache-Control; nothing else may appear)",
        );
    }

    public function test_basic_challenge_keeps_www_authenticate_before_json_headers(): void
    {
        // The OPDS challenge site renders status + a WWW-Authenticate header +
        // the {error, code} body. The legacy chain wrote the header between
        // status() and json(); adoption keeps it first in the map because
        // json() only ever APPENDS its two seeds. A browser/e-reader pops the
        // Basic dialog on this header, so its exact position is contract.
        $validator = static fn (string $u, string $p): ?string => null;

        $request = new Request();
        $request->path = '/opds/v1.2';
        $request->headers = ['AUTHORIZATION' => 'Basic ' . base64_encode('alice:wrong')];

        $response = SignedUrlMiddleware::forOpds($validator, new SignedUrl('b3-corpus-secret', 3600))($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(401, $response->statusCode);
        $this->assertSame(
            "{\"error\":\"Unauthorized\",\"code\":\"auth.required\"}",
            $response->body,
        );
        $this->assertSame(
            ['WWW-Authenticate', 'Content-Type', 'Cache-Control'],
            array_keys($response->headers),
            'challenge header order moved',
        );
        $this->assertSame('Basic realm="Phlix OPDS", charset="UTF-8"', $response->headers['WWW-Authenticate']);
    }

    public function test_non_opds_rejection_carries_no_challenge_header(): void
    {
        $request = new Request();
        $request->path = '/api/v1/photo/photos/p1/full';

        $response = (new SignedUrlMiddleware(false, 'Phlix', null, new SignedUrl('b3-corpus-secret', 3600)))($request);

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(401, $response->statusCode);
        $this->assertSame(
            "{\"error\":\"Unauthorized\",\"code\":\"auth.required\"}",
            $response->body,
        );
        $this->assertSame(
            ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
            $response->headers,
        );
    }
}
