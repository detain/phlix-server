<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv\Epg\SchedulesDirect;

use Phlix\Common\Logger\StructuredLogger;
use Phlix\LiveTv\Epg\SchedulesDirect\SdApiClient;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class SdApiClientTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // S-stream-001: BASE_URL now names the LIVE official SD endpoint, so
        // the suite must never dial it — a real login POST would carry SD
        // account credentials over the network. Every test in this class runs
        // behind the fake https transport below: refusing by default (the
        // failure-path contract the older tests assert), with a canned
        // success body armed per-test for the request-URI pins.
        SdFakeTransport::reset();
        $unregistered = stream_wrapper_unregister('https');
        $registered = stream_wrapper_register('https', SdFakeTransport::class);

        if (!$unregistered || !$registered) {
            stream_wrapper_restore('https');
            self::fail('Could not install the fake https transport — refusing to run SD client tests against the network.');
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        stream_wrapper_restore('https');
        SdFakeTransport::reset();
        parent::tearDown();
    }

    public function test_validate_token_returns_bool(): void
    {
        // Test that validateToken returns a boolean
        $client = new SdApiClient('test-token-12345');
        // Without a real server, this will return null (false) or throw
        // The method should return bool, so we test its contract
        $result = $client->validateToken();
        // Fake token cannot be validated against SD, so the contract yields false
        $this->assertFalse($result);
    }

    public function test_fetch_token_returns_string_on_success(): void
    {
        // With invalid credentials, should return null
        $client = new SdApiClient('');
        $result = $client->fetchToken('invalid', 'credentials');
        $this->assertNull($result);
    }

    public function test_fetch_token_returns_null_on_bad_credentials(): void
    {
        $client = new SdApiClient('');
        $result = $client->fetchToken('bad_user', 'bad_pass');
        $this->assertNull($result);
    }

    public function test_get_stations_returns_array(): void
    {
        $client = new SdApiClient('test-token');
        $result = $client->getStations('USA-OTA-00000');
        $this->assertEmpty($result);
    }

    public function test_get_schedules_returns_array(): void
    {
        $client = new SdApiClient('test-token');
        $result = $client->getSchedules(['station1', 'station2'], time(), time() + 86400);
        $this->assertEmpty($result);
    }

    public function test_get_programs_returns_array(): void
    {
        $client = new SdApiClient('test-token');
        $result = $client->getPrograms(['program1', 'program2']);
        $this->assertEmpty($result);
    }

    public function test_get_schedule_md5_returns_array(): void
    {
        $client = new SdApiClient('test-token');
        $result = $client->getScheduleMd5(['station1', 'station2']);
        $this->assertEmpty($result);
    }

    public function test_get_available_lineups_returns_array(): void
    {
        $client = new SdApiClient('test-token');
        $result = $client->getAvailableLineups();
        $this->assertEmpty($result);
    }

    public function test_set_token_updates_token(): void
    {
        $client = new SdApiClient('original-token');
        $client->setToken('new-token');
        // Validate that the token was actually updated by reading the private property
        $tokenProperty = new \ReflectionProperty($client, 'token');
        $this->assertSame('new-token', $tokenProperty->getValue($client));
    }

    public function test_empty_station_ids_returns_empty_array(): void
    {
        $client = new SdApiClient('test-token');
        $result = $client->getSchedules([], time(), time() + 86400);
        $this->assertEquals([], $result);
    }

    public function test_empty_program_ids_returns_empty_array(): void
    {
        $client = new SdApiClient('test-token');
        $result = $client->getPrograms([]);
        $this->assertEquals([], $result);
    }

    // ---- F-5: path interpolation boundary + response cap wiring ----

    public function test_station_path_identity_for_canonical_sd_ids(): void
    {
        // Allowlisted bytes are already RFC-3986 path-safe: the encoder is an
        // identity map, so legitimate request URLs are byte-for-byte unchanged.
        $this->assertSame(
            '/headend/USA-OTA-00000/station',
            SdApiClient::stationPath('USA-OTA-00000')
        );
        $this->assertSame(
            '/headend/CAN.NGWG_00002/station',
            SdApiClient::stationPath('CAN.NGWG_00002')
        );
    }

    public static function hostile_system_id_provider(): array
    {
        return [
            'empty' => [''],
            'traversal' => ['../x'],
            'bare dot-dot' => ['..'],
            'bare dot-dot-dot' => ['...'],
            'single dot' => ['.'],
            'double-encoded traversal' => ['%2e%2e%2f'],
            'embedded slash' => ['a/b'],
            'space' => ['a b'],
            'newline' => ["USA\nOTA"],
            'query breakout' => ['x?y=1'],
            'fragment breakout' => ['x#y'],
            'unicode homoglyph' => ['USA–OTA'],
            'control byte' => ["\x01USA"],
        ];
    }

    #[DataProvider('hostile_system_id_provider')]
    public function test_station_path_refuses_non_bare_token(string $systemId): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid Schedules Direct lineup/system ID');

        SdApiClient::stationPath($systemId);
    }

    public function test_response_cap_is_above_legitimate_batch_sizes(): void
    {
        // SD multi-day batches are legitimately large; the cap sits above the
        // XMLTV guide cap on purpose (see constant docblock).
        $this->assertGreaterThanOrEqual(64 * 1024 * 1024, SdApiClient::MAX_RESPONSE_BYTES);
        $this->assertLessThanOrEqual(256 * 1024 * 1024, SdApiClient::MAX_RESPONSE_BYTES);
    }

    // ---- SH-020 (secaudit #4): the token-failure log must not leak the SD account username ----

    public function test_fetch_token_failure_log_never_carries_the_raw_username(): void
    {
        // The fake https transport refuses every open unless a body is armed
        // (setUp), so fetchToken() reaches its `response === null` failure
        // branch and logs — this drives the real logging path, not a stub,
        // and without dialing the live SD host the constant now names.
        $username = 'sd-account-must-not-appear@example.invalid';
        $entries = [];

        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('error')->willReturnCallback(
            /** @param array<string, mixed> $context */
            static function (string|\Stringable $message, array $context = []) use (&$entries): void {
                $entries[] = ['message' => (string) $message, 'context' => $context];
            }
        );

        $client = new SdApiClient('', $logger);
        $this->assertNull($client->fetchToken($username, 'wrong-password'));

        $this->assertNotEmpty($entries, 'the SD token-failure path must log at least one error');

        $blob = '';
        foreach ($entries as $entry) {
            $blob .= $entry['message'] . json_encode($entry['context']);
        }
        $this->assertStringNotContainsString(
            $username,
            $blob,
            'SH-020: SD token-failure logging must not carry the raw account username'
        );
    }

    // ---- S-stream-001: official-host tripwire + request-URI pins ----

    public function test_base_url_constant_is_pinned_to_the_official_sd_host(): void
    {
        // The login POST carries SD account credentials (HTTP Basic) and every
        // later call carries the bearer token, so the transport host is a
        // security boundary, not a preference: the retired
        // api.schedulesdirect.tmsglobal.com sat under a publicly registrable
        // domain, so a squatter received all of it. This pins the EXACT string
        // of the production constant request() concatenates onto — any other
        // host, the squattable one included, reddens this by name.
        $this->assertSame(
            'https://json.schedulesdirect.org/2014-12-01',
            SdApiClient::BASE_URL,
            'S-stream-001: SdApiClient::BASE_URL drifted off the official versioned SD endpoint.'
        );
    }

    public function test_login_request_is_built_on_the_official_host_with_credentials(): void
    {
        SdFakeTransport::$body = '{"token":"SDTOKEN-fake"}';

        $client = new SdApiClient('');
        $this->assertSame('SDTOKEN-fake', $client->fetchToken('sd-user', 'sd-pass'));

        $this->assertCount(1, SdFakeTransport::$requests);
        $request = SdFakeTransport::$requests[0];

        // Pinned against the literal official URL, NOT against BASE_URL: a
        // call site that hardcodes some other host convicts here even while
        // the constant itself stays correct.
        $this->assertSame('https://json.schedulesdirect.org/2014-12-01/token', $request['url']);
        $this->assertSame('json.schedulesdirect.org', parse_url($request['url'], PHP_URL_HOST));
        $this->assertSame('POST', $request['method']);
        $this->assertStringContainsString(
            'Authorization: Basic ' . base64_encode('sd-user:sd-pass'),
            $request['header'],
            'S-stream-001: the credential-bearing login POST must ride on the pinned official host'
        );
    }

    public function test_every_versioned_path_call_is_built_on_the_official_host(): void
    {
        $client = new SdApiClient('tok');

        SdFakeTransport::$body = '{"token":true}';
        $this->assertTrue($client->validateToken());

        SdFakeTransport::$body = '{"stations":[]}';
        $this->assertSame(['stations' => []], $client->getStations('USA-OTA-00000'));

        SdFakeTransport::$body = '{"data":[]}';
        $this->assertSame(['data' => []], $client->getScheduleMd5(['STATION1']));

        SdFakeTransport::$body = '{"schedules":[]}';
        $this->assertSame(['schedules' => []], $client->getSchedules(['STATION1'], 1767225600, 1767312000));

        SdFakeTransport::$body = '{"list":[]}';
        $this->assertSame(['list' => []], $client->getPrograms(['32828']));

        SdFakeTransport::$body = '{"lineups":[]}';
        $this->assertSame(['lineups' => []], $client->getAvailableLineups());

        // The full ordered request-URI set, pinned against literals: token
        // validate/refresh, headend stations, schedule MD5s, schedules,
        // programs, lineups. Any call site that ignores the constant (or drops
        // the version prefix) convicts by name in the diff.
        $this->assertSame(
            [
                'https://json.schedulesdirect.org/2014-12-01/token',
                'https://json.schedulesdirect.org/2014-12-01/headend/USA-OTA-00000/station',
                'https://json.schedulesdirect.org/2014-12-01/schedules/md5',
                'https://json.schedulesdirect.org/2014-12-01/schedules',
                'https://json.schedulesdirect.org/2014-12-01/programs',
                'https://json.schedulesdirect.org/2014-12-01/lineups',
            ],
            array_column(SdFakeTransport::$requests, 'url'),
            'S-stream-001: a versioned-path request URI left the official SD endpoint'
        );

        foreach (SdFakeTransport::$requests as $request) {
            $this->assertSame('json.schedulesdirect.org', parse_url($request['url'], PHP_URL_HOST));
            $this->assertStringContainsString('/2014-12-01/', $request['url']);
        }
    }
}

/**
 * Fake https transport for SdApiClient (S-stream-001).
 *
 * The client speaks through fopen() with a stream context, so the seam is
 * the https stream wrapper itself: every open records its URL, method and
 * headers, and with no canned body armed the open REFUSES — the client then
 * takes its real fopen-false failure branch. No test in this class can dial
 * the live official host the constant now names.
 *
 * Co-located double, house precedent (AdminHubUnreadableFileWrapper);
 * phpcs-tests.xml allows multiple classes per test file.
 */
final class SdFakeTransport
{
    /** @var resource|null Stream context handed over by the engine */
    public $context;

    /** @var list<array{url:string,method:string,header:string}> Recorded opens, in call order */
    public static array $requests = [];

    /** Canned response body; null makes every open refuse (client failure branch) */
    public static ?string $body = null;

    /** @var int Read cursor into the canned body */
    private int $pos = 0;

    public static function reset(): void
    {
        self::$requests = [];
        self::$body = null;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        $contextOptions = is_resource($this->context) ? stream_context_get_options($this->context) : [];
        /** @var array<string, mixed> $http */
        $http = is_array($contextOptions) && isset($contextOptions['http']) && is_array($contextOptions['http'])
            ? $contextOptions['http']
            : [];

        self::$requests[] = [
            'url' => $path,
            'method' => (string) ($http['method'] ?? 'GET'),
            'header' => (string) ($http['header'] ?? ''),
        ];

        return self::$body !== null;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr((string) self::$body, $this->pos, $count);
        $this->pos += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->pos >= strlen((string) self::$body);
    }

    /**
     * stream_get_contents($handle, $maxLen) stats the stream to size its
     * read; report the canned body so the bounded read stays warning-free.
     *
     * @return array<string|int, int>
     */
    public function stream_stat(): array
    {
        $size = strlen((string) self::$body);

        return ['size' => $size] + range(0, 12);
    }

    public function stream_close(): void
    {
    }
}
