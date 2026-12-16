<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Discovery\Mdns;

use PHPUnit\Framework\TestCase;
use Phlix\Discovery\Mdns\MdnsDiscovery;
use Phlix\Discovery\Mdns\MdnsService;
use Phlix\Discovery\Mdns\MdnsSocket;

/**
 * Pins for the SRV-target pin-or-refuse boundary and the scan memoization
 * (phlix-server-devices-001 / phlix-server-devices-005).
 *
 * The socket is faked by subclassing: MdnsDiscovery talks to it only through
 * query()/parseResponse(), so canned record shapes exercise the real guard,
 * cache and cap code paths without touching a network stack.
 */
final class MdnsDiscoveryGuardTest extends TestCase
{
    public function testSrvTargetWithLinkLocalLiteralIsRefused(): void
    {
        $socket = $this->socketWith(
            ['Living-Room._googlecast._tcp.local.'],
            ['Living-Room._googlecast._tcp.local.' => $this->srv('169.254.169.254')]
        );

        $discovery = new MdnsDiscovery($socket, null);

        $this->assertSame([], $discovery->discoverChromecast());
        $this->assertSame(1, $socket->srvQueries, 'refusal must not stop the scan, only the service');
        $this->assertSame(0, $socket->txtQueries, 'a refused target must never be TXT-resolved into a dialable record');
    }

    public function testSrvTargetWithLoopbackLiteralIsRefused(): void
    {
        $socket = $this->socketWith(
            ['Living-Room._googlecast._tcp.local.'],
            ['Living-Room._googlecast._tcp.local.' => $this->srv('127.0.0.1')]
        );

        $discovery = new MdnsDiscovery($socket, null);

        $this->assertSame([], $discovery->discoverChromecast());
    }

    public function testSrvTargetWithPublicIpLiteralIsRefused(): void
    {
        // A spoofed responder pointing the cast path at arbitrary internet
        // hosts is the exact SSRF shape devices-001 describes.
        $socket = $this->socketWith(
            ['Living-Room._googlecast._tcp.local.'],
            ['Living-Room._googlecast._tcp.local.' => $this->srv('93.184.216.34')]
        );

        $discovery = new MdnsDiscovery($socket, null);

        $this->assertSame([], $discovery->discoverChromecast());
    }

    public function testHostnameTargetIsPinnedToSameWindowLanAddress(): void
    {
        $instance = 'My-Chromecast._googlecast._tcp.local.';
        $socket = $this->socketWith(
            [$instance],
            [$instance => $this->srv('cast-42.local.', 8009, [
                // Decoy: an address record for a DIFFERENT name must not be
                // usable for this target even though it is LAN-allowed.
                ['name' => 'other-42.local.', 'type' => MdnsSocket::QTYPE_A, 'data' => '10.9.9.9'],
                ['name' => 'cast-42.local.', 'type' => MdnsSocket::QTYPE_A, 'data' => '192.168.1.42'],
            ])]
        );

        $discovery = new MdnsDiscovery($socket, null);
        $services = $discovery->discoverChromecast();

        $this->assertCount(1, $services);
        $this->assertInstanceOf(MdnsService::class, $services[0]);
        $this->assertSame('192.168.1.42', $services[0]->host, 'the same-window address must replace the raw hostname');
        $this->assertSame(8009, $services[0]->port);
        $this->assertSame($instance, $services[0]->name);
        $this->assertSame(['id=abc123'], $services[0]->txtRecords);
        $this->assertSame(1, $socket->txtQueries);
    }

    public function testHostnameTargetWithOnlyRefusedWindowAddressIsRefused(): void
    {
        $instance = 'My-Chromecast._googlecast._tcp.local.';
        $socket = $this->socketWith(
            [$instance],
            [$instance => $this->srv('evil.local.', 8009, [
                ['name' => 'evil.local.', 'type' => MdnsSocket::QTYPE_A, 'data' => '127.0.0.1'],
            ])]
        );

        $discovery = new MdnsDiscovery($socket, null);

        $this->assertSame([], $discovery->discoverChromecast());
    }

    public function testHostnameTargetWithoutSameWindowAddressIsRefused(): void
    {
        // No A/AAAA in the response window: dial-time name resolution would
        // re-open the spoofing window, so the service must be dropped.
        $instance = 'My-Chromecast._googlecast._tcp.local.';
        $socket = $this->socketWith(
            [$instance],
            [$instance => $this->srv('somewhere.local.')]
        );

        $discovery = new MdnsDiscovery($socket, null);

        $this->assertSame([], $discovery->discoverChromecast());
    }

    public function testSuccessfulScanIsMemoizedWithinTtl(): void
    {
        $instance = 'My-Chromecast._googlecast._tcp.local.';
        $socket = $this->socketWith(
            [$instance],
            [$instance => $this->srv('cast-42.local.', 8009, [
                ['name' => 'cast-42.local.', 'type' => MdnsSocket::QTYPE_A, 'data' => '192.168.1.42'],
            ])]
        );

        $discovery = new MdnsDiscovery($socket, null);
        $first = $discovery->discoverChromecast();
        $second = $discovery->discoverChromecast();

        $this->assertSame($first, $second);
        $this->assertSame(1, $socket->ptrQueries, 'repeated discover() must be served from the scan cache');
        $this->assertSame(1, $socket->srvQueries);
        $this->assertSame(1, $socket->txtQueries);
    }

    public function testEmptyScanIsNegativelyCached(): void
    {
        $socket = $this->socketWith([], []);

        $discovery = new MdnsDiscovery($socket, null);
        $first = $discovery->discoverChromecast();
        $second = $discovery->discoverChromecast();

        $this->assertCount(0, $first, 'a segment that answers nothing must yield no services');
        $this->assertSame($first, $second, 'the empty answer must be served from the negative cache');
        $this->assertSame(1, $socket->ptrQueries, 'an idle segment must not re-park the worker every call');
    }

    public function testSubQueryFanOutIsCapped(): void
    {
        $instances = [];
        $specs = [];
        for ($i = 0; $i < MdnsDiscovery::MAX_INSTANCES_PER_SCAN + 3; $i++) {
            $name = 'Spam-' . $i . '._googlecast._tcp.local.';
            $instances[] = $name;
            // Link-local targets: each SRV is queried (counting the sub-query)
            // and refused by policy.
            $specs[$name] = $this->srv('169.254.169.254');
        }

        $socket = $this->socketWith($instances, $specs);

        $discovery = new MdnsDiscovery($socket, null);
        $this->assertSame([], $discovery->discoverChromecast());

        $this->assertSame(
            MdnsDiscovery::MAX_INSTANCES_PER_SCAN,
            $socket->srvQueries,
            'a flooding responder must not turn one scan into N blocking round-trips'
        );
    }

    /**
     * @param list<string> $instances
     * @param array<string, array<string, mixed>> $srvByInstance
     */
    private function socketWith(array $instances, array $srvByInstance): MdnsGuardFakeSocket
    {
        return new MdnsGuardFakeSocket($instances, $srvByInstance);
    }

    /**
     * @param list<array{name: string, type: int, data: string}> $addresses
     *
     * @return array<string, mixed>
     */
    private function srv(string $target, int $port = 8009, array $addresses = []): array
    {
        return ['target' => $target, 'port' => $port, 'addresses' => $addresses];
    }
}

/**
 * Canned-answer socket: query() returns synthetic response tokens and
 * parseResponse() expands them into the record shapes the real parser emits
 * (['name','type','data'], with A/AAAA data as address strings).
 *
 * In-file second class: test-only fixture precedent (phpcs-tests.xml excludes
 * PSR1.Classes.ClassDeclaration.MultipleClasses); keeps the fake beside its
 * pins and off the autoload path.
 */
final class MdnsGuardFakeSocket extends MdnsSocket
{
    public int $ptrQueries = 0;

    public int $srvQueries = 0;

    public int $txtQueries = 0;

    /** @var list<string> */
    private array $instances;

    /** @var array<string, array<string, mixed>> */
    private array $srvByInstance;

    /**
     * @param list<string> $instances
     * @param array<string, array<string, mixed>> $srvByInstance
     */
    public function __construct(array $instances, array $srvByInstance)
    {
        parent::__construct(null, 1);

        $this->instances = $instances;
        $this->srvByInstance = $srvByInstance;
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function query(string $name, int $qtype = self::QTYPE_PTR, ?int $timeoutSecs = null): array
    {
        if ($qtype === self::QTYPE_PTR) {
            $this->ptrQueries++;

            return $this->instances === [] ? [] : ['PTR:' . $name];
        }

        if ($qtype === self::QTYPE_SRV) {
            $this->srvQueries++;

            return isset($this->srvByInstance[$name]) ? ['SRV:' . $name] : [];
        }

        if ($qtype === self::QTYPE_TXT) {
            $this->txtQueries++;

            return ['TXT:' . $name];
        }

        return [];
    }

    /**
     * @return array<string, mixed>|null
     */
    #[\Override]
    public function parseResponse(string $data): ?array
    {
        if (str_starts_with($data, 'PTR:')) {
            $queried = substr($data, 4);
            $records = [];
            foreach ($this->instances as $instance) {
                $records[] = [
                    'name' => $queried,
                    'type' => self::QTYPE_PTR,
                    'data' => ['ptr' => $instance],
                ];
            }

            return ['records' => $records];
        }

        if (str_starts_with($data, 'SRV:')) {
            $instance = substr($data, 4);
            /** @var array<string, mixed> $spec */
            $spec = $this->srvByInstance[$instance];
            /** @var string $target */
            $target = $spec['target'];
            /** @var int $port */
            $port = $spec['port'];

            $records = [[
                'name' => $instance,
                'type' => self::QTYPE_SRV,
                'data' => ['priority' => 0, 'weight' => 0, 'port' => $port, 'target' => $target],
            ]];

            /** @var list<array{name: string, type: int, data: string}> $addresses */
            $addresses = $spec['addresses'];
            foreach ($addresses as $address) {
                $records[] = $address;
            }

            return ['records' => $records];
        }

        if (str_starts_with($data, 'TXT:')) {
            return ['records' => [[
                'name' => substr($data, 4),
                'type' => self::QTYPE_TXT,
                'data' => ['txt' => ['id=abc123']],
            ]]];
        }

        return null;
    }

    #[\Override]
    public function close(): void
    {
        // No socket was ever opened by this fake.
    }
}
