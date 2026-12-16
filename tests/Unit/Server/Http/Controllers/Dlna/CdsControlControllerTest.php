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
use Phlix\Server\Http\Controllers\Dlna\CdsControlController;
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
use SimpleXMLElement;
use Workerman\MySQL\Connection;

/**
 * Envelope-behavior pins for POST /cds/control (S-server-http-12, finding
 * phlix-server-http-015): the empty-SOAP fault arm, the processControl
 * pass-through arm, the fault builder's XML escaping, and the LAN gate that
 * is the ONLY thing standing between this endpoint and the SOAP surface
 * (DLNA has no auth — the lesson {@see \Phlix\Tests\Unit\Dlna\DlnaStreamRouteTest}
 * was written for; these tests drive the REAL {@see Application::loadCdsRoutes()}
 * through {@see Application::dispatch()} for exactly that reason).
 *
 * ## DEFECT DISCOVERED WHILE WRITING THESE PINS (Content-Type clobber)
 *
 * `CdsControlController::handle()` sets an explicit
 * `->header('Content-Type', 'application/xml; charset=utf-8')` on BOTH arms and
 * then calls `Response::text()` — which UNCONDITIONALLY overwrites the
 * Content-Type header with `text/plain; charset=utf-8` (see
 * `src/Server/Http/Response.php`, the `text()` body, verified at the pinned
 * tip). The wire therefore answers SOAP with a text/plain media type; the
 * explicit header is dead code. These tests pin the OBSERVABLE committed
 * behavior — asserting `application/xml` here would be a fixture that fails on
 * day one. The DeviceDescription path uses `Response::xml()` and is honest;
 * the contrast is pinned in {@see DeviceDescriptionControllerTest}.
 *
 * RED ON SOURCE CHANGE: if a later lane fixes `Response::text()` (or inverts
 * the controller to `->xml()`), the two `text/plain; charset=utf-8` pins below
 * go red — flip them to `application/xml; charset=utf-8`; that is the intended
 * fix signal, not a test defect. (src/ is outside this step's lock pathset.)
 *
 * Arms pinned here are 400/404/500-style refusals and 200 pass-through; the
 * plan's hoped-for 503 does not exist in these controllers (disclosed in the
 * step's commit body).
 */
final class CdsControlControllerTest extends TestCase
{
    private const CONTROL_BODY = '<?xml version="1.0"?><s:Envelope>s:Body-BYTES</s:Envelope>';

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

    /**
     * Bootstrap the config overlay against a throwaway `config/dlna.php` with the
     * CDS enabled — the shipped default is `cds_enabled = false`, under which the
     * rails do not exist at all (posture pinned by DlnaStreamRouteTest).
     */
    private function bootstrapCdsEnabledConfig(): void
    {
        $dir = sys_get_temp_dir() . '/phlix_cdscfg_' . uniqid('', true) . '/config';
        mkdir($dir, 0o777, true);
        $this->mintedConfigRoots[] = dirname($dir);
        file_put_contents($dir . '/dlna.php', '<?php return ' . var_export(['cds_enabled' => true], true) . ";\n");

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);
        EffectiveConfig::bootstrap($db, null, $dir);
    }

    /**
     * A PSR-11 container over a fixed map (absent keys throw, as PHP-DI does).
     *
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
     * Build an {@see Application} whose routes come from the REAL
     * `loadCdsRoutes()`; the settings mock's default `getEffective()` returns
     * null, which keeps the shipped LAN-restricted posture.
     *
     * @param (MockObject&CdsServer)|null $cds
     *
     * @return array{app: Application, router: Router, cds: MockObject&CdsServer}
     */
    private function bootCds(?CdsServer $cds = null): array
    {
        $cds ??= $this->createMock(CdsServer::class);

        // The stream/rail registrations inside loadCdsRoutes() each consult the
        // container; supplying mocks keeps the silent-catch branches unexercised
        // (a default LoggerFactory write during the suite is venue noise we do
        // not want to depend on). ContentDirectory stays absent: that rail is
        // not part of this finding's surface.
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

    /**
     * @param string $rawBody the SOAP payload exactly as the socket delivered it
     */
    private function controlRequest(string $rawBody, string $peerIp = '127.0.0.1'): Request
    {
        $request = new Request();
        $request->method = 'POST';
        $request->path = DlnaRoutes::CDS_CONTROL;
        $request->remoteIp = $peerIp;
        $request->rawBody = $rawBody;

        return $request;
    }

    /**
     * STRUCTURAL PROOF (anti-vacuity, S239 lesson): the POST rail is really
     * registered by the production loader, points at this controller, and lives
     * inside the allowlist group. `loadCdsRoutes()` swallows its own registration
     * errors silently — a deleted or renamed rail would otherwise make every
     * dispatch below answer router-404 and quietly hollow out these tests.
     *
     * RED ON REVERT: moving POST /cds/control out of the group (or out of the
     * loader) reddens this by name.
     */
    public function test_the_control_rail_is_registered_in_the_allowlist_group(): void
    {
        $this->bootstrapCdsEnabledConfig();

        $routes = $this->bootCds()['router']->getRoutes();

        $entry = null;
        foreach ($routes['POST'] ?? [] as $candidate) {
            if (($candidate['path'] ?? null) === DlnaRoutes::CDS_CONTROL) {
                $entry = $candidate;
                break;
            }
        }

        self::assertIsArray($entry, 'POST ' . DlnaRoutes::CDS_CONTROL . ' must be registered by loadCdsRoutes().');
        self::assertInstanceOf(CdsControlController::class, $entry['handler'][0]);
        self::assertSame('handle', $entry['handler'][1]);

        $hasAllowlist = false;
        foreach ($entry['middleware'] as $middleware) {
            if ($middleware instanceof DlnaAllowlistMiddleware) {
                $hasAllowlist = true;
            }
        }

        self::assertTrue(
            $hasAllowlist,
            'POST ' . DlnaRoutes::CDS_CONTROL . ' must sit inside the allowlist group — DLNA has no auth.',
        );
    }

    /**
     * THE FAULT ARM: an empty SOAP body is refused with a well-formed UPnP
     * fault envelope at 400 — the exact three fields a ControlPoint greps:
     * faultcode `s:Client`, faultstring `Empty SOAP body`.
     *
     * The Content-Type pin below is the DEFECT pin described in the class
     * header (text() clobbers the controller's application/xml header).
     * `Response::text()` seeds no Cache-Control, so the 400 arm carries none —
     * pinned as a cache-posture fact, not a law.
     */
    public function test_an_empty_soap_body_answers_the_client_fault_envelope_at_400(): void
    {
        $this->bootstrapCdsEnabledConfig();

        $booted = $this->bootCds();
        $booted['cds']->expects(self::never())->method('processControl');

        $response = $booted['app']->dispatch($this->controlRequest(''));

        self::assertSame(400, $response->statusCode);
        self::assertStringContainsString('<s:Fault>', $response->body);
        self::assertStringContainsString('<faultcode>s:Client</faultcode>', $response->body);
        self::assertStringContainsString('<faultstring>Empty SOAP body</faultstring>', $response->body);

        $parsed = new SimpleXMLElement($response->body);
        $fault = $parsed->xpath('//s:Fault')[0];
        self::assertSame('s:Client', (string) $fault->faultcode);

        self::assertSame(
            'text/plain; charset=utf-8',
            $response->headers['Content-Type'] ?? null,
            'DEFECT pin: Response::text() clobbers the controller\'s application/xml header — '
            . 'flip with the source fix (see class docblock).',
        );
        self::assertArrayNotHasKey('Cache-Control', $response->headers);
    }

    /**
     * THE PASS-THROUGH ARM: a non-empty body is handed to CdsServer verbatim and
     * the SOAP answer reaches the wire BYTE-EXACT — no re-encoding, no wrapping.
     * `Cache-Control: no-cache, must-revalidate` survives the dispatch because
     * text() touches only Content-Type.
     *
     * RED ON REVERT: wrapping or re-encoding the response body reddens the
     * byte-equality; dropping the group middleware would instead show up in the
     * structural test.
     */
    public function test_a_processed_soap_request_passes_through_byte_exact_at_200(): void
    {
        $this->bootstrapCdsEnabledConfig();

        $cds = $this->createMock(CdsServer::class);
        $cds->expects(self::once())
            ->method('processControl')
            ->with(self::controlRaw())
            ->willReturn(self::CONTROL_BODY);

        $booted = $this->bootCds($cds);
        $response = $booted['app']->dispatch($this->controlRequest(self::controlRaw()));

        self::assertSame(200, $response->statusCode);
        self::assertSame(self::CONTROL_BODY, $response->body);
        self::assertSame('no-cache, must-revalidate', $response->headers['Cache-Control'] ?? null);
        self::assertSame(
            'text/plain; charset=utf-8',
            $response->headers['Content-Type'] ?? null,
            'DEFECT pin (200 arm): same text() clobber as the 400 arm — flip with the source fix.',
        );
    }

    /**
     * The raw request bytes the handler must forward to processControl: the SOAP
     * action a real renderer sends (quotes and ampersands included, to prove the
     * raw body is neither escaped nor rewritten on the way through).
     */
    private static function controlRaw(): string
    {
        return '<?xml version="1.0" encoding="utf-8"?>'
            . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/">'
            . '<s:Body><u:Browse xmlns:u="urn:schemas-upnp-org:service:ContentDirectory:1">'
            . '<ObjectID>0&"x"</ObjectID></u:Browse></s:Body></s:Envelope>';
    }

    /**
     * THE ESCAPING LOCK: the private fault builder runs BOTH interpolated fields
     * through htmlspecialchars(…, ENT_XML1 | ENT_QUOTES, 'UTF-8'), so fault text
     * can never break out of its element (an error string that echoed caller
     * bytes is the classic XML-injection face of SOAP). Invoked directly via
     * reflection — this pins the builder itself, not just the shipped
     * constant-strings of the two public arms.
     *
     * RED ON REVERT: dropping ENT_XML1|ENT_QUOTES (or the call entirely) leaves
     * raw poison bytes in the envelope and reddens every assertion below.
     */
    public function test_the_fault_builder_escapes_both_interpolated_fields(): void
    {
        $poison = '<script>"quotes"&\'apos\'';

        $controller = new CdsControlController($this->createMock(CdsServer::class));
        $build = new ReflectionMethod(CdsControlController::class, 'buildFaultResponse');

        $xml = $build->invoke($controller, $poison, $poison);

        // ENT_XML1 selects XML predefined entities, so the apostrophe escapes as
        // &apos; (an HTML4-era build would emit &#039;) — both forms are legal,
        // and the round-trip below is what actually matters.
        foreach (['&lt;', '&gt;', '&quot;', '&amp;'] as $entity) {
            self::assertStringContainsString($entity, $xml, "fault field must escape to {$entity}.");
        }
        self::assertMatchesRegularExpression('/(&#039;|&apos;)/', $xml);
        self::assertStringNotContainsString('<script>', $xml);
        self::assertStringNotContainsString('"quotes"', $xml);

        $parsed = new SimpleXMLElement($xml);
        $fault = $parsed->xpath('//s:Fault')[0];
        self::assertSame('s:' . $poison, (string) $fault->faultcode, 'the literal must survive the round-trip decoded');
        self::assertSame($poison, (string) $fault->faultstring);
    }

    /**
     * THE LAN GATE: an off-allowlist peer is refused with 403 `dlna.forbidden`
     * BEFORE the handler runs — processControl provably never called. A public
     * peer reaching the SOAP surface would mean the library is browsable by
     * anyone who can open a socket.
     */
    public function test_an_off_allowlist_peer_cannot_reach_the_control_rail(): void
    {
        $this->bootstrapCdsEnabledConfig();

        $cds = $this->createMock(CdsServer::class);
        $cds->expects(self::never())->method('processControl');

        $booted = $this->bootCds($cds);
        $response = $booted['app']->dispatch($this->controlRequest(self::controlRaw(), '203.0.113.7'));

        self::assertSame(403, $response->statusCode);
        self::assertStringNotContainsString('s:Fault', $response->body);

        /** @var array{error?: string, code?: string} $body */
        $body = json_decode($response->body, true);
        self::assertSame('dlna.forbidden', $body['code'] ?? null);
    }
}
