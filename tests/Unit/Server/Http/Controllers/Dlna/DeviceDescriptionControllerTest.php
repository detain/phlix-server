<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers\Dlna;

use Phlix\Admin\SettingsRepository;
use Phlix\Config\EffectiveConfig;
use Phlix\Dlna\CdsServer;
use Phlix\Dlna\DlnaRoutes;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\LibraryRootJail;
use Phlix\Plugins\Util\RecursiveDelete;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\Controllers\Dlna\DeviceDescriptionController;
use Phlix\Server\Http\Middleware\DlnaAllowlistMiddleware;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Router;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Workerman\MySQL\Connection;

/**
 * Envelope-behavior pins for the UPnP device description rails (S-server-http-12,
 * finding phlix-server-http-015). This is the CONTRAST case to
 * {@see CdsControlControllerTest}: the description handler builds its reply with
 * `Response::xml()`, so the `application/xml; charset=utf-8` media type it
 * declares is the media type that actually reaches the wire, and its
 * `Cache-Control: no-cache, must-revalidate` survives. A renderer's very first
 * HTTP contact with Phlix is this GET — if the description were served with the
 * wrong media type or a cacheable freshness lifetime, discovery would die before
 * Browse was ever attempted.
 *
 * The two paths (`/dlna/description.xml` and the legacy `/description.xml`)
 * share ONE controller instance registered twice — a drift between them would
 * re-create the original DLNA outage family (advertised path ≠ served path), so
 * both rails are pinned structurally and behaviourally.
 */
final class DeviceDescriptionControllerTest extends TestCase
{
    private const DESCRIPTION_XML = '<?xml version="1.0" encoding="utf-8"?>'
        . '<root xmlns="urn:schemas-upnp-org:device-1-0"><device><friendlyName>Phlix</friendlyName></device></root>';

    /** @var list<string> minted config roots removed in tearDown (S439 zero-residue). */
    private array $mintedConfigRoots = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        EffectiveConfig::reset();
    }

    #[\Override]
    protected function tearDown(): void
    {
        EffectiveConfig::reset();
        foreach ($this->mintedConfigRoots as $root) {
            RecursiveDelete::remove($root);
        }
        $this->mintedConfigRoots = [];
        parent::tearDown();
    }

    private function bootstrapCdsEnabledConfig(): void
    {
        $dir = sys_get_temp_dir() . '/phlix_ddscfg_' . uniqid('', true) . '/config';
        mkdir($dir, 0o777, true);
        $this->mintedConfigRoots[] = dirname($dir);
        file_put_contents($dir . '/dlna.php', '<?php return ' . var_export(['cds_enabled' => true], true) . ";\n");

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);
        EffectiveConfig::bootstrap($db, null, $dir);
    }

    /**
     * @param array<string, object> $map
     */
    private function container(array $map): ContainerInterface
    {
        return new class ($map) implements ContainerInterface {
            /** @param array<string, object> $map */
            public function __construct(private readonly array $map)
            {
            }

            #[\Override]
            public function get(string $id): mixed
            {
                if (!isset($this->map[$id])) {
                    throw new class ('Not found: ' . $id) extends \RuntimeException implements
                        NotFoundExceptionInterface
                    {
                    };
                }

                return $this->map[$id];
            }

            #[\Override]
            public function has(string $id): bool
            {
                return isset($this->map[$id]);
            }
        };
    }

    /**
     * @param (MockObject&CdsServer)|null $cds
     *
     * @return array{app: Application, router: Router, cds: MockObject&CdsServer}
     */
    private function bootCds(?CdsServer $cds = null): array
    {
        $cds ??= $this->createMock(CdsServer::class);

        // Same container-completeness posture as CdsControlControllerTest: the
        // optional rails inside loadCdsRoutes() stay exercisable without tripping
        // their silent catch branches.
        $jailDb = $this->createMock(Connection::class);
        $jailDb->method('query')->willReturn([]);

        $container = $this->container([
            CdsServer::class           => $cds,
            SettingsRepository::class  => $this->createMock(SettingsRepository::class),
            ItemRepository::class      => $this->createMock(ItemRepository::class),
            LibraryRootJail::class     => new LibraryRootJail($jailDb),
        ]);

        $app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        $router = new Router($container);

        (new ReflectionProperty(Application::class, 'container'))->setValue($app, $container);
        (new ReflectionProperty(Application::class, 'router'))->setValue($app, $router);

        (new ReflectionMethod(Application::class, 'loadCdsRoutes'))->invoke($app);

        return ['app' => $app, 'router' => $router, 'cds' => $cds];
    }

    private function descriptionRequest(string $path, string $peerIp = '127.0.0.1'): Request
    {
        $request = new Request();
        $request->method = 'GET';
        $request->path = $path;
        $request->remoteIp = $peerIp;

        return $request;
    }

    /**
     * @param array<string, mixed> $routes
     * @return array{handler: array{0: object, 1: string}, middleware: list<object>}|null
     */
    private function findGetRail(array $routes, string $templatePath): ?array
    {
        foreach ($routes['GET'] ?? [] as $candidate) {
            if (($candidate['path'] ?? null) === $templatePath) {
                /** @var array{handler: array{0: object, 1: string}, middleware: list<object>} $candidate */
                return $candidate;
            }
        }

        return null;
    }

    /**
     * STRUCTURAL PROOF (anti-vacuity, S239 lesson): BOTH description rails are
     * registered by the production loader, share the SAME controller instance
     * answering 'handle', and each carries the allowlist middleware. A silently
     * swallowed registration error in loadCdsRoutes() would otherwise leave the
     * behavioural tests below dispatching against router-404.
     *
     * RED ON REVERT: dropping either registration, or serving the two paths from
     * divergent handlers, reddens this by name.
     */
    public function test_both_description_rails_are_registered_in_the_allowlist_group(): void
    {
        $this->bootstrapCdsEnabledConfig();

        $routes = $this->bootCds()['router']->getRoutes();

        $modern = $this->findGetRail($routes, DlnaRoutes::DESCRIPTION);
        $legacy = $this->findGetRail($routes, '/description.xml');

        self::assertIsArray($modern, 'GET ' . DlnaRoutes::DESCRIPTION . ' must be registered.');
        self::assertIsArray($legacy, 'GET /description.xml (legacy) must be registered.');

        self::assertInstanceOf(DeviceDescriptionController::class, $modern['handler'][0]);
        self::assertSame('handle', $modern['handler'][1]);
        self::assertSame(
            $legacy['handler'][0],
            $modern['handler'][0],
            'Both rails must share ONE controller instance — divergent registrations are the '
            . 'advertised-path/served-path drift family that caused the original DLNA outage.',
        );

        foreach (['modern' => $modern, 'legacy' => $legacy] as $label => $entry) {
            $hasAllowlist = false;
            foreach ($entry['middleware'] as $middleware) {
                if ($middleware instanceof DlnaAllowlistMiddleware) {
                    $hasAllowlist = true;
                }
            }

            self::assertTrue($hasAllowlist, "The {$label} description rail must sit inside the allowlist group.");
        }
    }

    /**
     * THE HONEST MEDIA TYPE (the CdsControl contrast): xml() sets, and keeps,
     * `application/xml; charset=utf-8`; Cache-Control survives at exactly
     * `no-cache, must-revalidate` — no fresher, no cacheable. Bytes are the
     * CdsServer answer byte-exact; no SOAP re-encoding happens on this path.
     *
     * RED ON REVERT: switching the builder to text() (the CDS control bug) or
     * re-serialising the XML reddens the media-type / byte-equality pins.
     */
    public function test_the_modern_rail_serves_bytes_with_the_honest_xml_media_type_and_no_cache(): void
    {
        $this->bootstrapCdsEnabledConfig();

        $cds = $this->createMock(CdsServer::class);
        $cds->expects(self::once())->method('getDeviceDescriptionXml')->willReturn(self::DESCRIPTION_XML);

        $booted = $this->bootCds($cds);
        $response = $booted['app']->dispatch($this->descriptionRequest(DlnaRoutes::DESCRIPTION));

        self::assertSame(200, $response->statusCode);
        self::assertSame(self::DESCRIPTION_XML, $response->body);
        self::assertSame('application/xml; charset=utf-8', $response->headers['Content-Type'] ?? null);
        self::assertSame('no-cache, must-revalidate', $response->headers['Cache-Control'] ?? null);
    }

    /**
     * CONSEQUENCE: the legacy `/description.xml` path — the one SSDP LOCATION
     * headers and older firmware still request — answers IDENTICALLY: same
     * bytes, same media type, same freshness. Two paths, one contract.
     */
    public function test_the_legacy_rail_answers_identically_to_the_modern_one(): void
    {
        $this->bootstrapCdsEnabledConfig();

        $cds = $this->createMock(CdsServer::class);
        $cds->method('getDeviceDescriptionXml')->willReturn(self::DESCRIPTION_XML);

        $booted = $this->bootCds($cds);
        $legacy = $booted['app']->dispatch($this->descriptionRequest('/description.xml'));

        self::assertSame(200, $legacy->statusCode);
        self::assertSame(self::DESCRIPTION_XML, $legacy->body);
        self::assertSame('application/xml; charset=utf-8', $legacy->headers['Content-Type'] ?? null);
        self::assertSame('no-cache, must-revalidate', $legacy->headers['Cache-Control'] ?? null);
    }

    /**
     * THE LAN GATE: an off-allowlist peer cannot even read the device
     * description — 403 `dlna.forbidden` before the handler runs
     * (getDeviceDescriptionXml provably never called). The description is not
     * secret, but serving it confirms a live DLNA server to internet peers;
     * the shipped posture is absent-to-strangers, and this rail does not get to
     * be the exception.
     */
    public function test_an_off_allowlist_peer_cannot_fetch_the_description(): void
    {
        $this->bootstrapCdsEnabledConfig();

        $cds = $this->createMock(CdsServer::class);
        $cds->expects(self::never())->method('getDeviceDescriptionXml');

        $booted = $this->bootCds($cds);
        $response = $booted['app']->dispatch($this->descriptionRequest(DlnaRoutes::DESCRIPTION, '203.0.113.7'));

        self::assertSame(403, $response->statusCode);
        self::assertStringNotContainsString('friendlyName', $response->body);

        /** @var array{code?: string} $body */
        $body = json_decode($response->body, true);
        self::assertSame('dlna.forbidden', $body['code'] ?? null);
    }
}
