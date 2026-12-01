<?php

/**
 * Phlix media server test: S-http-28 request-size ceiling pin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Workerman;

use Phlix\Server\Runtime\ListenEndpoints;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Workerman\Connection\TcpConnection;

/**
 * The HTTP worker's request-size ceiling must be OURS — a named constant
 * assigned on every accepted connection — not a silently inherited vendor
 * default (finding phlix-server-http-034, low).
 *
 * Before S-http-28 the effective ceiling was Workerman's static
 * `TcpConnection::$defaultMaxPackageSize` (10 MiB), copied onto every
 * connection by the vendor itself. It failed closed (oversized
 * `Content-Length` answered `413`, chunked input was capped at the same
 * number), but no file in this repo named the value, so a vendor default
 * change would have moved the production 413 line silently. `start.php`
 * now assigns {@see ListenEndpoints::DEFAULT_HTTP_MAX_PACKAGE_SIZE} in the
 * HTTP worker's `onConnect`, and this test pins the wiring three ways:
 * the constant's value (reflection), the assignment shape (a comment-
 * stripped parse pin in the {@see \Phlix\Tests\Unit\Server\Runtime\HttpWorkerQuotaWiringTest}
 * house — comments removed first, so the pin cannot be satisfied by the
 * explanation block sitting next to the code it pins), and the deliberate
 * exclusion of the WebSocket rail (its `maxPackageSize` gates WS frames
 * and stays inherited by decision, documented in
 * `docs/dev/REQUEST_SIZE_LIMITS.md`).
 *
 * The vendor-mirror test is a tripwire on purpose: a Workerman upgrade
 * that moves `$defaultMaxPackageSize` reddens it to force a conscious
 * decision — keep our ceiling or follow the vendor — never a silent drift.
 */
final class HttpRequestSizeCeilingGuardTest extends TestCase
{
    /** The shipped ceiling, in bytes: 10 MiB. */
    private const EXPECTED_CEILING_BYTES = 10485760;

    public function test_the_named_ceiling_constant_is_public_and_pinned_to_ten_mebibytes(): void
    {
        $constant = (new ReflectionClass(ListenEndpoints::class))
            ->getReflectionConstant('DEFAULT_HTTP_MAX_PACKAGE_SIZE');

        self::assertNotFalse(
            $constant,
            'ListenEndpoints must declare DEFAULT_HTTP_MAX_PACKAGE_SIZE — the HTTP '
            . 'request-size ceiling needs a named owner in this repo',
        );
        self::assertTrue($constant->isPublic(), 'the ceiling constant must be public: start.php reads it');
        self::assertSame(
            self::EXPECTED_CEILING_BYTES,
            $constant->getValue(),
            'the pinned ceiling is 10 MiB (10485760 bytes); changing it means updating '
            . 'docs/dev/REQUEST_SIZE_LIMITS.md in the same commit',
        );
    }

    public function test_start_php_assigns_the_ceiling_from_the_constant_on_http_connections(): void
    {
        $code = $this->startPhpWithoutComments();

        // The guard is vacuous unless the hook exists at all.
        self::assertStringContainsString(
            '$httpWorker->onConnect',
            $code,
            'start.php must set onConnect on the HTTP worker',
        );

        // The shipped shape: the closure body assigns maxPackageSize from the
        // named constant. Replacing the constant with a literal — or dropping
        // the assignment — reddens this pin.
        self::assertMatchesRegularExpression(
            '/\$httpWorker->onConnect\s*=\s*static\s+function\s*\([^)]*\)\s*(:\s*void\s*)?\{\s*'
            . '\$connection->maxPackageSize\s*=\s*ListenEndpoints::DEFAULT_HTTP_MAX_PACKAGE_SIZE\s*;\s*\}/',
            $code,
            'the HTTP worker onConnect must assign maxPackageSize from '
            . 'ListenEndpoints::DEFAULT_HTTP_MAX_PACKAGE_SIZE — a magic number here '
            . 'un-names the owner and restores the S-http-28 defect',
        );

        // A literal ceiling must never come back alongside or instead of the constant.
        self::assertDoesNotMatchRegularExpression(
            '/->maxPackageSize\s*=\s*\d+/',
            $code,
            'start.php must not assign maxPackageSize from a raw literal — the value '
            . 'belongs to the named constant and the guard test',
        );
    }

    public function test_the_websocket_rail_stays_inherited_by_decision(): void
    {
        $code = $this->startPhpWithoutComments();

        $wsPos = strpos($code, '$wsWorker = new Worker(');
        self::assertIsInt(
            $wsPos,
            'start.php must still boot the WebSocket worker section — this pin is '
            . 'meaningless if that block is ever renamed or removed',
        );

        self::assertStringNotContainsString(
            'maxPackageSize',
            substr($code, $wsPos),
            'the WebSocket rail deliberately keeps the inherited vendor default '
            . '(S-http-28 owns the HTTP listener only); opting the WS worker in is a '
            . 'documented decision — change the constant story in '
            . 'docs/dev/REQUEST_SIZE_LIMITS.md if you flip it',
        );
    }

    public function test_the_pinned_ceiling_mirrors_the_vendor_default_so_413_behavior_is_preserved(): void
    {
        $vendorDefault = (new ReflectionClass(TcpConnection::class))
            ->getStaticPropertyValue('defaultMaxPackageSize');

        self::assertIsInt($vendorDefault);
        self::assertSame(
            ListenEndpoints::DEFAULT_HTTP_MAX_PACKAGE_SIZE,
            $vendorDefault,
            'S-http-28 moved ownership, not behavior: the named ceiling equals '
            . 'Workerman\'s TcpConnection::$defaultMaxPackageSize, so oversized '
            . 'Content-Length requests keep answering 413 exactly as before. A red '
            . 'here means the vendor default drifted — decide deliberately whether '
            . 'this repo follows or holds, then update the constant, this test, and '
            . 'docs/dev/REQUEST_SIZE_LIMITS.md together',
        );
    }

    public function test_the_limit_is_documented_naming_the_value_and_its_owner(): void
    {
        $docPath = dirname(__DIR__, 4) . '/docs/dev/REQUEST_SIZE_LIMITS.md';
        self::assertFileExists($docPath, 'the deploy doc S-http-28 owes must exist');

        $doc = file_get_contents($docPath);
        self::assertIsString($doc);
        self::assertStringContainsString(
            (string) self::EXPECTED_CEILING_BYTES,
            $doc,
            'REQUEST_SIZE_LIMITS.md must name the ceiling value in bytes',
        );
        self::assertStringContainsString(
            'DEFAULT_HTTP_MAX_PACKAGE_SIZE',
            $doc,
            'REQUEST_SIZE_LIMITS.md must name the constant that owns the ceiling',
        );
    }

    /** start.php source with all comments removed. */
    private function startPhpWithoutComments(): string
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/start.php');
        self::assertIsString($source);

        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $out .= $token[1];
                continue;
            }
            $out .= $token;
        }

        return $out;
    }
}
