<?php

/**
 * Phlix media server component: tests for the hub TLS opt-out split warning.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Config;

use Phlix\Common\Logger\StructuredLogger;
use Phlix\Hub\Ed25519KeyManager;
use Phlix\Hub\HttpClientFactoryInterface;
use Phlix\Hub\HttpClientInterface;
use Phlix\Hub\HttpResponse;
use Phlix\Hub\HubClient;
use Phlix\Hub\HubClientException;
use Phlix\Hub\HubJwtValidator;
use Phlix\Hub\HubTlsPosture;
use Phlix\Hub\JwksCache;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * phlix-server-devices-053: two independent knobs gate the two legs of ONE hub
 * pairing — `PHLIX_HUB_PAIRING_REQUIRE_TLS` on the claim/enrollment exchange
 * and `PHLIX_HUB_JWKS_REQUIRE_TLS` on the trust-anchor fetch. Both default ON,
 * so the shipped posture is symmetric; opting a single leg out produces an
 * http-pairing/https-JWKS split (or the reverse) that nothing on disk named,
 * because each gate only ever mentioned its own knob.
 *
 * The cure is a recording, not a gate: {@see HubTlsPosture} reads the pair
 * together and logs ONE warning line, once per worker process, from both
 * gates. No verdict changes — the pairing leg still throws while it is still
 * required, the JWKS leg still refuses its own fetch.
 *
 * These cases pin (a) the line for BOTH asymmetric combinations, (b) its
 * absence when the posture is symmetric, (c) the once-per-process latch and
 * its documented test seam, and (d) that BOTH gate sites actually emit it
 * beside their own per-leg warning — a helper no caller calls would pass (a)
 * and (b) forever.
 */
final class HubTlsOptOutSplitWarningTest extends TestCase
{
    /** The substring that identifies the cross-knob record among leg records. */
    private const SPLIT_MARKER = 'Hub TLS opt-out is split across one pairing';

    /** @var list<string> env keys this suite mutates (restored in tearDown) */
    private const TOUCHED_ENV = [
        HubTlsPosture::PAIRING_KNOB,
        HubTlsPosture::JWKS_KNOB,
    ];

    /** @var array<string, string|false> */
    private array $envBackup = [];

    private string $tmpDir = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TOUCHED_ENV as $key) {
            $this->envBackup[$key] = getenv($key);
            putenv($key);
        }

        // The documented test seam (the auth-069 / SH-033 latch idiom): every
        // case starts with an unarmed once-per-process warning.
        unset($GLOBALS[HubTlsPosture::SPLIT_WARN_LATCH]);

        $this->tmpDir = sys_get_temp_dir() . '/phlix-hub-split-posture-' . uniqid();
        mkdir($this->tmpDir, 0700, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        $this->envBackup = [];
        unset($GLOBALS[HubTlsPosture::SPLIT_WARN_LATCH]);

        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tmpDir);
        }
        $this->tmpDir = '';

        parent::tearDown();
    }

    private function knob(string $name, ?string $value): void
    {
        putenv($value === null ? $name : $name . '=' . $value);
    }

    public function test_only_pairing_opted_out_names_the_split_pairing(): void
    {
        $this->knob(HubTlsPosture::PAIRING_KNOB, '0');

        $line = HubTlsPosture::splitWarning();

        $this->assertIsString($line);
        $this->assertStringContainsString(self::SPLIT_MARKER, $line);
        $this->assertStringContainsString(HubTlsPosture::PAIRING_KNOB . ' is opted out', $line);
        $this->assertStringContainsString(HubTlsPosture::JWKS_KNOB . ' still fails closed', $line);
    }

    public function test_only_jwks_opted_out_names_the_split_pairing(): void
    {
        $this->knob(HubTlsPosture::JWKS_KNOB, '0');

        $line = HubTlsPosture::splitWarning();

        $this->assertIsString($line);
        $this->assertStringContainsString(self::SPLIT_MARKER, $line);
        $this->assertStringContainsString(HubTlsPosture::JWKS_KNOB . ' is opted out', $line);
        $this->assertStringContainsString(HubTlsPosture::PAIRING_KNOB . ' still fails closed', $line);
    }

    /**
     * Both legs at their shipped default (the real unset posture) is not a
     * split: the line must stay silent, or it would shout on every install.
     */
    public function test_nothing_is_named_when_both_knobs_are_defaulted(): void
    {
        $this->assertNull(HubTlsPosture::splitWarning());
    }

    /**
     * The symmetric opt-out — both legs off — is a whole-link decision, not a
     * split, so it earns no cross-knob line either.
     */
    public function test_nothing_is_named_when_both_knobs_are_opted_out(): void
    {
        $this->knob(HubTlsPosture::PAIRING_KNOB, '0');
        $this->knob(HubTlsPosture::JWKS_KNOB, 'off');

        $this->assertNull(HubTlsPosture::splitWarning());
    }

    public function test_nothing_is_named_when_both_knobs_are_explicitly_required(): void
    {
        $this->knob(HubTlsPosture::PAIRING_KNOB, '1');
        $this->knob(HubTlsPosture::JWKS_KNOB, 'true');

        $this->assertNull(HubTlsPosture::splitWarning());
    }

    /**
     * The line is ONE line, and it never borrows the word the two per-leg
     * warnings are counted by. Both halves are load-bearing: a multi-line
     * record is not "a single warning line", and `cleartext` is the handle
     * devices-012/013's own records are filtered on (the two
     * `..._cleartext_..._warns_and_proceeds` cases) — a cross-knob record
     * wearing that word would silently change those counts.
     */
    public function test_the_warning_is_one_line_and_stays_out_of_the_leg_records(): void
    {
        $this->knob(HubTlsPosture::JWKS_KNOB, '0');

        $line = HubTlsPosture::splitWarning();

        $this->assertIsString($line);
        $this->assertStringNotContainsString("\n", $line);
        $this->assertStringNotContainsString('cleartext', strtolower($line));
    }

    public function test_the_line_is_logged_once_per_process_and_the_latch_is_the_seam(): void
    {
        $this->knob(HubTlsPosture::PAIRING_KNOB, '0');

        $records = [];
        $logger = $this->recordingLogger($records);

        HubTlsPosture::warnIfSplit($logger);
        HubTlsPosture::warnIfSplit($logger);
        HubTlsPosture::warnIfSplit($logger);

        $this->assertCount(1, $this->splitRecords($records));

        // Re-arming the documented seam must let it fire again: a latch that
        // could never be cleared would leave the first case in the suite the
        // only one ever measured.
        unset($GLOBALS[HubTlsPosture::SPLIT_WARN_LATCH]);
        HubTlsPosture::warnIfSplit($logger);

        $this->assertCount(2, $this->splitRecords($records));
    }

    /**
     * Wiring leg 1: the pairing gate actually emits the line, and emitting it
     * changes nothing about its own verdict — the opted-out leg still proceeds.
     */
    public function test_the_pairing_gate_emits_the_split_line_and_still_proceeds(): void
    {
        $this->knob(HubTlsPosture::PAIRING_KNOB, '0');

        $records = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('warning')->willReturnCallback(
            static function (string|\Stringable $message) use (&$records): void {
                $records[] = (string) $message;
            }
        );

        $client = new HubClient(
            new Ed25519KeyManager($this->tmpDir . '/key.pem'),
            $this->claimRespondingHttpClient(),
            $logger,
            $this->tmpDir,
        );
        $result = $client->initiatePairing('http://hub.example.com', 'Test Server');

        $this->assertSame('ABCD-1234', $result->claimCode);
        $this->assertCount(1, $this->splitRecords($records));
    }

    /**
     * Wiring leg 2: the JWKS gate emits the SAME line beside its own per-leg
     * warning — the cross-knob record supplements the posture record, it does
     * not replace it.
     */
    public function test_the_jwks_gate_emits_the_split_line_beside_its_own_warning(): void
    {
        $this->knob(HubTlsPosture::JWKS_KNOB, '0');

        $records = [];
        $logger = $this->recordingLogger($records);

        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturn(new HttpResponse(200, [], ['keys' => []]));
        $factory = $this->createMock(HttpClientFactoryInterface::class);
        $factory->method('create')->willReturn($httpClient);

        $validator = new HubJwtValidator(
            'http://hub.example.com/.well-known/jwks.json',
            $factory,
            $logger,
            'test-server',
            new JwksCache(900),
            900,
            0,
        );
        $validator->refreshJwks();

        $this->assertSame([$this->expectedLine()], $this->splitRecords($records));
        $this->assertNotEmpty(array_filter(
            $records,
            static fn (string $message): bool => str_contains($message, 'cleartext'),
        ), 'the JWKS leg keeps its own cleartext posture warning');
    }

    /**
     * A split posture must not soften the leg that is still required: with the
     * JWKS leg opted out and pairing still defaulted, the pairing gate still
     * refuses the cleartext exchange — and the refusal is where the operator
     * learns about the split.
     */
    public function test_the_pairing_gate_still_refuses_while_the_jwks_leg_is_opted_out(): void
    {
        $this->knob(HubTlsPosture::JWKS_KNOB, '0');

        $records = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('warning')->willReturnCallback(
            static function (string|\Stringable $message) use (&$records): void {
                $records[] = (string) $message;
            }
        );

        $client = new HubClient(
            new Ed25519KeyManager($this->tmpDir . '/key.pem'),
            $this->claimRespondingHttpClient(),
            $logger,
            $this->tmpDir,
        );

        try {
            $client->initiatePairing('http://hub.example.com', 'Test Server');
            $this->fail('Expected cleartext non-loopback pairing to stay refused');
        } catch (HubClientException $e) {
            $this->assertSame('CLEARTEXT_PAIRING_REFUSED', $e->getErrorCode());
        }

        $this->assertCount(1, $this->splitRecords($records));
    }

    /**
     * Absence at the gate, not only in the helper: a symmetric posture (both
     * legs off) still warns per leg and stays silent on the cross-knob line.
     */
    public function test_the_pairing_gate_stays_silent_when_both_legs_are_opted_out(): void
    {
        $this->knob(HubTlsPosture::PAIRING_KNOB, '0');
        $this->knob(HubTlsPosture::JWKS_KNOB, '0');

        $records = [];
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('warning')->willReturnCallback(
            static function (string|\Stringable $message) use (&$records): void {
                $records[] = (string) $message;
            }
        );

        $client = new HubClient(
            new Ed25519KeyManager($this->tmpDir . '/key.pem'),
            $this->claimRespondingHttpClient(),
            $logger,
            $this->tmpDir,
        );
        $client->initiatePairing('http://hub.example.com', 'Test Server');

        $this->assertSame([], $this->splitRecords($records));
        $this->assertNotEmpty(array_filter(
            $records,
            static fn (string $message): bool => str_contains($message, 'cleartext'),
        ), 'the per-leg warning still belongs to its own gate');
    }

    /** @param list<string> $records */
    private function recordingLogger(array &$records): AbstractLogger
    {
        return new class ($records) extends AbstractLogger {
            /** @param list<string> $records */
            public function __construct(
                private array &$records,
            ) {
            }

            #[\Override]
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = (string) $message;
            }
        };
    }

    private function claimRespondingHttpClient(): HttpClientInterface
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('post')->willReturn(new HttpResponse(200, [], [
            'claimCode' => 'ABCD-1234',
            'expiresIn' => 600,
            'claimId' => 'claim-uuid-123',
            'hubBaseUrl' => 'https://hub.example.com',
        ]));

        return $httpClient;
    }

    /**
     * The line the helper owes for the CURRENT environment, read where it is
     * compared so the wording is never duplicated in this file.
     */
    private function expectedLine(): string
    {
        $line = HubTlsPosture::splitWarning();
        $this->assertIsString($line);

        return $line;
    }

    /**
     * @param list<string> $records
     *
     * @return list<string>
     */
    private function splitRecords(array $records): array
    {
        return array_values(array_filter(
            $records,
            static fn (string $message): bool => str_contains($message, self::SPLIT_MARKER),
        ));
    }
}
