<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers\Admin;

use Phlix\Server\Integrations\Lastfm\LastfmApi;
use Phlix\Server\Integrations\Lastfm\LastfmConfig;
use Phlix\Server\Integrations\Lastfm\LastfmOAuthStateStore;
use Phlix\Server\Integrations\Lastfm\LastfmSessionRepository;
use Phlix\Server\Http\Controllers\Admin\LastfmController;
use Phlix\Server\Http\Request;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see LastfmController}.
 *
 * Covers the JSON/SPA OAuth surface ({@see LastfmController::apiAuthorize()} /
 * {@see LastfmController::apiCallback()}). The legacy Smarty SSR connect page
 * retired with the rest of the server-side Smarty UI (D-SRV-DEL).
 */
final class LastfmControllerTest extends TestCase
{
    /**
     * SRV-M16/M15 test-hermeticity law (CallbackUrl class docblock): every
     * test that depends on PHLIX_DOMAIN sets it here and the ambient value
     * is restored in tearDown — the suite must pass with the env var set OR
     * unset in the developer/CI shell.
     */
    private string|false $ambientDomain = false;

    #[\Override]
    protected function setUp(): void
    {
        $this->ambientDomain = getenv('PHLIX_DOMAIN');
        putenv('PHLIX_DOMAIN=phlix.test');
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->ambientDomain === false) {
            putenv('PHLIX_DOMAIN');
        } else {
            putenv('PHLIX_DOMAIN=' . $this->ambientDomain);
        }
    }

    /**
     * `GET /api/v1/oauth/lastfm` (apiAuthorize) when Last.fm is configured must
     * 302-redirect straight to the Last.fm auth URL, carrying the api_key and a
     * `cb` that points at the NEW `/api/v1/oauth/lastfm/callback` DERIVED FROM
     * THE REQUEST HOST ONLY WHEN THE HOST MATCHES THE OPERATOR-ALLOWLISTED
     * PHLIX_DOMAIN (SRV-M15 — the raw Host header is attacker-controlled;
     * an un-allowlisted host refuses the flow, it is never interpolated).
     * NOT the legacy operator callback_url.
     */
    public function testApiAuthorizeRedirectsToLastfmWhenConfigured(): void
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => 'test-api-key',
            'shared_secret' => 'test-shared-secret',
            'enabled'       => true,
            // Legacy operator callback — must NOT be used by the new flow.
            'callback_url'  => 'https://example.test/admin/lastfm/callback',
        ]);
        $store = new InMemoryLastfmOAuthStateStore();
        $controller = new LastfmController(
            $config,
            $this->createMock(LastfmSessionRepository::class),
            $this->createMock(LastfmApi::class),
            $store,
        );

        $request = new Request();
        $request->userId = 'user-1';
        $request->headers = ['HOST' => 'phlix.test', 'X-FORWARDED-PROTO' => 'https'];

        $response = $controller->apiAuthorize($request, []);

        self::assertSame(302, $response->statusCode);
        $location = $response->headers['Location'] ?? '';
        self::assertStringContainsString('last.fm/api/auth', $location);
        self::assertStringContainsString('api_key=test-api-key', $location);

        // A CSRF state was generated and stored bound to the initiating user.
        self::assertCount(1, $store->entries);
        $state = array_key_first($store->entries);
        self::assertIsString($state);
        self::assertNotSame('', $state);
        self::assertSame('user-1', $store->entries[$state]);

        // cb points at the new API callback on the request host, carrying the
        // freshly issued state (the whole cb URL is URL-encoded inside the
        // last.fm auth URL, so the encoded callback + state both appear).
        $expectedCb = 'https://phlix.test/api/v1/oauth/lastfm/callback?state=' . $state;
        self::assertStringContainsString('cb=' . rawurlencode($expectedCb), $location);
        self::assertStringNotContainsString('admin%2Flastfm%2Fcallback', $location);
    }

    /**
     * SRV-M15: with NO operator-allowlisted host (PHLIX_DOMAIN unset) the
     * request Host is NOT trusted — the flow must refuse back to
     * `?lastfm=not_configured`, seed ZERO state entries, and never emit a
     * last.fm URL carrying an attacker-influenceable callback.
     */
    public function testApiAuthorizeRefusesWithoutAllowListedHost(): void
    {
        putenv('PHLIX_DOMAIN');

        try {
            [$controller, $store] = $this->usableController();

            $request = new Request();
            $request->userId = 'user-1';
            $request->headers = ['HOST' => 'phlix.test', 'X-FORWARDED-PROTO' => 'https'];

            $response = $controller->apiAuthorize($request, []);

            self::assertSame(302, $response->statusCode);
            self::assertSame(
                '/app/admin/services?lastfm=not_configured',
                $response->headers['Location'] ?? '',
            );
            self::assertCount(0, $store->entries);
            self::assertStringNotContainsString('last.fm', (string) ($response->headers['Location'] ?? ''));
        } finally {
            putenv('PHLIX_DOMAIN=phlix.test');
        }
    }

    /**
     * SRV-M15: an attacker-controlled Host that does not match the
     * operator-allowlisted PHLIX_DOMAIN is REFUSED — the raw header never
     * reaches the OAuth `cb` parameter (Host-header trust → account-token
     * exfiltration to an attacker domain was the shipped bypass).
     */
    public function testApiAuthorizeRefusesHostOutsideAllowList(): void
    {
        [$controller, $store] = $this->usableController();

        $request = new Request();
        $request->userId = 'user-1';
        $request->headers = ['HOST' => 'evil.test', 'X-FORWARDED-PROTO' => 'https'];

        $response = $controller->apiAuthorize($request, []);

        self::assertSame(302, $response->statusCode);
        self::assertSame(
            '/app/admin/services?lastfm=not_configured',
            $response->headers['Location'] ?? '',
        );
        self::assertCount(0, $store->entries);
        self::assertStringNotContainsString('evil.test', (string) ($response->headers['Location'] ?? ''));
    }

    /**
     * SRV-M15: an operator-configured ABSOLUTE callback that targets the API
     * callback path is honored verbatim (resolve STEP 1) even with no
     * PHLIX_DOMAIN — the config is operator input, not request input.
     */
    public function testApiAuthorizeHonorsConfiguredCallbackPointingAtApiPath(): void
    {
        putenv('PHLIX_DOMAIN');

        try {
            $config = LastfmConfig::fromArray([
                'api_key'       => 'test-api-key',
                'shared_secret' => 'test-shared-secret',
                'enabled'       => true,
                'callback_url'  => 'https://configured.test/api/v1/oauth/lastfm/callback',
            ]);
            $store = new InMemoryLastfmOAuthStateStore();
            $controller = new LastfmController(
                $config,
                $this->createMock(LastfmSessionRepository::class),
                $this->createMock(LastfmApi::class),
                $store,
            );

            $request = new Request();
            $request->userId = 'user-1';
            $request->headers = ['HOST' => 'evil.test', 'X-FORWARDED-PROTO' => 'https'];

            $response = $controller->apiAuthorize($request, []);

            self::assertSame(302, $response->statusCode);
            $location = (string) ($response->headers['Location'] ?? '');
            self::assertStringContainsString('last.fm/api/auth', $location);
            self::assertCount(1, $store->entries);
            $state = (string) array_key_first($store->entries);
            $expectedCb = 'https://configured.test/api/v1/oauth/lastfm/callback?state=' . $state;
            self::assertStringContainsString('cb=' . rawurlencode($expectedCb), $location);
            self::assertStringNotContainsString('evil.test', $location);
        } finally {
            putenv('PHLIX_DOMAIN=phlix.test');
        }
    }

    /**
     * @return array{0: LastfmController, 1: InMemoryLastfmOAuthStateStore}
     */
    private function usableController(): array
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => 'test-api-key',
            'shared_secret' => 'test-shared-secret',
            'enabled'       => true,
        ]);
        $store = new InMemoryLastfmOAuthStateStore();
        $controller = new LastfmController(
            $config,
            $this->createMock(LastfmSessionRepository::class),
            $this->createMock(LastfmApi::class),
            $store,
        );

        return [$controller, $store];
    }

    /**
     * apiAuthorize with no authenticated user (should not happen behind
     * AdminMiddleware, but defended anyway) must NOT seed a state entry and
     * must 302 to `?lastfm=error`.
     */
    public function testApiAuthorizeRedirectsErrorWhenNoUser(): void
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => 'test-api-key',
            'shared_secret' => 'test-shared-secret',
            'enabled'       => true,
        ]);
        $store = new InMemoryLastfmOAuthStateStore();
        $controller = new LastfmController(
            $config,
            $this->createMock(LastfmSessionRepository::class),
            $this->createMock(LastfmApi::class),
            $store,
        );

        $request = new Request();
        $request->userId = '';

        $response = $controller->apiAuthorize($request, []);

        self::assertSame(302, $response->statusCode);
        self::assertSame(
            '/app/admin/services?lastfm=error',
            $response->headers['Location'] ?? '',
        );
        self::assertCount(0, $store->entries);
    }

    /**
     * apiAuthorize when Last.fm is NOT usable must 302 back to the SPA Services
     * page with `?lastfm=not_configured` — never render any Smarty page.
     */
    public function testApiAuthorizeRedirectsToSpaWhenNotConfigured(): void
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => '',
            'shared_secret' => '',
            'enabled'       => false,
        ]);
        $controller = new LastfmController(
            $config,
            $this->createMock(LastfmSessionRepository::class),
            $this->createMock(LastfmApi::class),
            // S-metadata-20: the store is required wiring now; the not-configured
            // short-circuit below never touches it — an inert in-memory seam.
            new InMemoryLastfmOAuthStateStore(),
        );

        $request = new Request();
        $request->userId = 'user-1';

        $response = $controller->apiAuthorize($request, []);

        self::assertSame(302, $response->statusCode);
        self::assertSame(
            '/app/admin/services?lastfm=not_configured',
            $response->headers['Location'] ?? '',
        );
    }

    /**
     * apiCallback with a VALID state + token must exchange it, persist the
     * session for the user BOUND TO THE STATE (recovered server-side, not from
     * the cookie), and 302 to `/app/admin/services?lastfm=connected`.
     */
    public function testApiCallbackSavesSessionAndRedirectsConnected(): void
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => 'k',
            'shared_secret' => 's',
            'enabled'       => true,
        ]);
        $sessions = $this->createMock(LastfmSessionRepository::class);
        $sessions->expects(self::once())
            ->method('save')
            ->with('user-1', 'sess-key-123');
        $api = $this->createMock(LastfmApi::class);
        $api->method('getSession')
            ->with('req-token')
            ->willReturn(['session_key' => 'sess-key-123', 'username' => 'lastfm-user']);

        $store = new InMemoryLastfmOAuthStateStore();
        $store->put('state-xyz', 'user-1');

        $controller = new LastfmController($config, $sessions, $api, $store);

        $request = new Request();
        $request->userId = 'user-1';
        $request->query = ['state' => 'state-xyz', 'token' => 'req-token'];

        $response = $controller->apiCallback($request, []);

        self::assertSame(302, $response->statusCode);
        self::assertSame(
            '/app/admin/services?lastfm=connected',
            $response->headers['Location'] ?? '',
        );
        // State was consumed (one-shot) by the callback.
        self::assertCount(0, $store->entries);
    }

    /**
     * apiCallback with a MISSING state must NOT call getSession (no exchange,
     * no save) and must 302 to `?lastfm=error`.
     */
    public function testApiCallbackRedirectsErrorWhenStateMissing(): void
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => 'k',
            'shared_secret' => 's',
            'enabled'       => true,
        ]);
        $sessions = $this->createMock(LastfmSessionRepository::class);
        $sessions->expects(self::never())->method('save');
        $api = $this->createMock(LastfmApi::class);
        $api->expects(self::never())->method('getSession');

        $controller = new LastfmController(
            $config,
            $sessions,
            $api,
            new InMemoryLastfmOAuthStateStore(),
        );

        $request = new Request();
        $request->userId = 'user-1';
        // token present but NO state → forged callback.
        $request->query = ['token' => 'req-token'];

        $response = $controller->apiCallback($request, []);

        self::assertSame(302, $response->statusCode);
        self::assertSame(
            '/app/admin/services?lastfm=error',
            $response->headers['Location'] ?? '',
        );
    }

    /**
     * apiCallback with an UNKNOWN/unissued state must NOT call getSession and
     * must 302 to `?lastfm=error` — the core CSRF defence.
     */
    public function testApiCallbackRedirectsErrorWhenStateUnknown(): void
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => 'k',
            'shared_secret' => 's',
            'enabled'       => true,
        ]);
        $sessions = $this->createMock(LastfmSessionRepository::class);
        $sessions->expects(self::never())->method('save');
        $api = $this->createMock(LastfmApi::class);
        $api->expects(self::never())->method('getSession');

        // Empty store → no state matches.
        $controller = new LastfmController(
            $config,
            $sessions,
            $api,
            new InMemoryLastfmOAuthStateStore(),
        );

        $request = new Request();
        $request->userId = 'user-1';
        $request->query = ['state' => 'never-issued', 'token' => 'req-token'];

        $response = $controller->apiCallback($request, []);

        self::assertSame(302, $response->statusCode);
        self::assertSame(
            '/app/admin/services?lastfm=error',
            $response->headers['Location'] ?? '',
        );
    }

    /**
     * apiCallback with a valid state but a MISSING token must 302 to
     * `?lastfm=error` (and consume the state) rather than 500/strand.
     */
    public function testApiCallbackRedirectsErrorWhenTokenMissing(): void
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => 'k',
            'shared_secret' => 's',
            'enabled'       => true,
        ]);
        $api = $this->createMock(LastfmApi::class);
        $api->expects(self::never())->method('getSession');

        $store = new InMemoryLastfmOAuthStateStore();
        $store->put('state-xyz', 'user-1');

        $controller = new LastfmController(
            $config,
            $this->createMock(LastfmSessionRepository::class),
            $api,
            $store,
        );

        $request = new Request();
        $request->userId = 'user-1';
        $request->query = ['state' => 'state-xyz'];

        $response = $controller->apiCallback($request, []);

        self::assertSame(302, $response->statusCode);
        self::assertSame(
            '/app/admin/services?lastfm=error',
            $response->headers['Location'] ?? '',
        );
    }

    /**
     * apiCallback when the token exchange fails (getSession returns null) must
     * 302 to `?lastfm=error`, never a JSON 502.
     */
    public function testApiCallbackRedirectsErrorWhenExchangeFails(): void
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => 'k',
            'shared_secret' => 's',
            'enabled'       => true,
        ]);
        $sessions = $this->createMock(LastfmSessionRepository::class);
        $sessions->expects(self::never())->method('save');
        $api = $this->createMock(LastfmApi::class);
        $api->method('getSession')->willReturn(null);

        $store = new InMemoryLastfmOAuthStateStore();
        $store->put('state-xyz', 'user-1');

        $controller = new LastfmController($config, $sessions, $api, $store);

        $request = new Request();
        $request->userId = 'user-1';
        $request->query = ['state' => 'state-xyz', 'token' => 'bad-token'];

        $response = $controller->apiCallback($request, []);

        self::assertSame(302, $response->statusCode);
        self::assertSame(
            '/app/admin/services?lastfm=error',
            $response->headers['Location'] ?? '',
        );
    }

    /**
     * apiCallback where the ambient cookie userId disagrees with the
     * state-bound userId must be rejected (302 error) and must NOT save.
     */
    public function testApiCallbackRejectsCookieUserMismatch(): void
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => 'k',
            'shared_secret' => 's',
            'enabled'       => true,
        ]);
        $sessions = $this->createMock(LastfmSessionRepository::class);
        $sessions->expects(self::never())->method('save');
        $api = $this->createMock(LastfmApi::class);
        $api->expects(self::never())->method('getSession');

        $store = new InMemoryLastfmOAuthStateStore();
        $store->put('state-xyz', 'user-1');

        $controller = new LastfmController($config, $sessions, $api, $store);

        $request = new Request();
        // Cookie says a DIFFERENT user than the one that initiated the flow.
        $request->userId = 'attacker-2';
        $request->query = ['state' => 'state-xyz', 'token' => 'req-token'];

        $response = $controller->apiCallback($request, []);

        self::assertSame(302, $response->statusCode);
        self::assertSame(
            '/app/admin/services?lastfm=error',
            $response->headers['Location'] ?? '',
        );
    }

    /**
     * S-metadata-20: the `$_SESSION`-backed fallback is deleted. A controller
     * wired with neither an explicit store nor a Connection MUST fail loudly
     * at construction — parking one-shot CSRF state in a global that is not
     * request-scoped under Workerman is never an acceptable default.
     */
    public function testConstructorWithoutStoreOrDbFailsLoud(): void
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => 'k',
            'shared_secret' => 's',
            'enabled'       => true,
        ]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('requires an OAuth state store');

        new LastfmController(
            $config,
            $this->createMock(LastfmSessionRepository::class),
            $this->createMock(LastfmApi::class),
        );
    }

    /**
     * Positive control for the fail-loud law: the production wiring shape
     * (no explicit store, a Connection instead) still constructs — the
     * DB-backed store is built from it. The Connection is a bare reflection
     * instance; DbLastfmOAuthStateStore only holds the handle at construction.
     */
    public function testConstructorWithDbBuildsTheDbBackedStore(): void
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => 'k',
            'shared_secret' => 's',
            'enabled'       => true,
        ]);
        /** @var Connection $db */
        $db = (new \ReflectionClass(Connection::class))->newInstanceWithoutConstructor();

        $controller = new LastfmController(
            $config,
            $this->createMock(LastfmSessionRepository::class),
            $this->createMock(LastfmApi::class),
            db: $db,
        );

        self::assertInstanceOf(LastfmController::class, $controller);
    }

    /**
     * S-lastfm-023 (owner ruling item 171): `status.username` is a STORED TRUTH.
     * When the authorization handshake recorded a Last.fm username, it is
     * reported verbatim.
     */
    public function testStatusReportsConfiguredUsernameWhenConnected(): void
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => 'k',
            'shared_secret' => 's',
            'enabled'       => true,
            'username'      => 'real-lastfm-user',
        ]);
        $sessions = $this->createMock(LastfmSessionRepository::class);
        $sessions->method('findByUserId')
            ->willReturn(['session_key' => 'sess-key-123']);
        $controller = new LastfmController(
            $config,
            $sessions,
            $this->createMock(LastfmApi::class),
            new InMemoryLastfmOAuthStateStore(),
        );

        $request = new Request();
        $request->userId = 'user-1';

        $decoded = json_decode((string) $controller->status($request, [])->body, true);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['connected']);
        self::assertSame('real-lastfm-user', $decoded['username']);
    }

    /**
     * S-lastfm-023 regression pin: with a connected session but NO configured
     * username, the retired fallback substituted the internal `$userId` — a
     * non-Last.fm string in a Last.fm-username slot. The field must answer
     * null instead. Pre-cure this assertion receives 'user-1' and fails.
     */
    public function testStatusUsernameIsNeverTheInternalUserId(): void
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => 'k',
            'shared_secret' => 's',
            'enabled'       => true,
        ]);
        $sessions = $this->createMock(LastfmSessionRepository::class);
        $sessions->method('findByUserId')
            ->willReturn(['session_key' => 'sess-key-123']);
        $controller = new LastfmController(
            $config,
            $sessions,
            $this->createMock(LastfmApi::class),
            new InMemoryLastfmOAuthStateStore(),
        );

        $request = new Request();
        $request->userId = 'user-1';

        $decoded = json_decode((string) $controller->status($request, [])->body, true);
        self::assertIsArray($decoded);
        self::assertTrue($decoded['connected']);
        self::assertNull($decoded['username']);
    }

    /**
     * S-lastfm-023: not connected → username null regardless of config.
     */
    public function testStatusUsernameNullWhenNotConnected(): void
    {
        $config = LastfmConfig::fromArray([
            'api_key'       => 'k',
            'shared_secret' => 's',
            'enabled'       => true,
            'username'      => 'real-lastfm-user',
        ]);
        $sessions = $this->createMock(LastfmSessionRepository::class);
        $sessions->method('findByUserId')
            ->willReturn(null);
        $controller = new LastfmController(
            $config,
            $sessions,
            $this->createMock(LastfmApi::class),
            new InMemoryLastfmOAuthStateStore(),
        );

        $request = new Request();
        $request->userId = 'user-1';

        $decoded = json_decode((string) $controller->status($request, [])->body, true);
        self::assertIsArray($decoded);
        self::assertFalse($decoded['connected']);
        self::assertNull($decoded['username']);
    }
}

/**
 * In-memory {@see LastfmOAuthStateStore} for controller tests — avoids the
 * `$_SESSION` global so tests stay isolated and inspectable.
 */
final class InMemoryLastfmOAuthStateStore implements LastfmOAuthStateStore
{
    /** @var array<string, string> state => userId */
    public array $entries = [];

    #[\Override]
    public function put(string $state, string $userId): void
    {
        $this->entries[$state] = $userId;
    }

    #[\Override]
    public function consume(string $state): ?string
    {
        if (!isset($this->entries[$state])) {
            return null;
        }
        $userId = $this->entries[$state];
        unset($this->entries[$state]);
        return $userId;
    }
}
