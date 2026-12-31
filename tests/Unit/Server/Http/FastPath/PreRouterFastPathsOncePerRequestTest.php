<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\FastPath;

use Phlix\Auth\SignedUrl;
use Phlix\Media\Storage\ArtworkStorage;
use Phlix\Media\Storage\AvatarStorage;
use Phlix\Server\Http\FastPath\PreRouterFastPaths;
use Phlix\Server\Http\Request;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Workerman\Protocols\Http\Request as WorkermanRequest;

/**
 * S-http-031 (finding phlix-server-http-068): the fast-path route patterns
 * must be evaluated ONCE per request, not twice.
 *
 * ## What this class is, honestly
 *
 * A HYBRID pin, and the two halves certify different things:
 *
 *  - the BEHAVIOURAL tests (arm shape, null cases, dispatch-with-arm serving)
 *    certify that couldHandle() returns the matched arm and that the arm
 *    carries the captures the serve path consumes — real inputs, real
 *    responses;
 *  - the CENSUS tests are STRUCTURAL, full stop. They read the source of
 *    PreRouterFastPaths.php (and the one HttpHandler call site) through
 *    Reflection and assert its shape: each of the three route patterns has
 *    exactly one preg_match call site in couldHandle() and exactly one in its
 *    serve method, and the serve-method site sits INSIDE the
 *    `$matches === null` guard, so an arm handed in from outside skips it.
 *
 * ⚠ What the structural half does NOT see (stated outright per the
 * S-stream-033 lesson): it cannot observe preg_match calls at runtime — the
 * production file's `use function preg_match;` binds those calls to the global
 * at compile time, so no test-side function definition can intercept them and
 * a true per-request counter is not reachable from PHPUnit. The census is a
 * source-shape proof: it convicts the double-match because the ONLY way the
 * guarded call site can run a second time for the same request is for the
 * guard to be removed or bypassed, and both moves redden these tests by name.
 * A future refactor that keeps the once-per-request law but changes the
 * spelling must update this census DELIBERATELY, not by reflex.
 */
final class PreRouterFastPathsOncePerRequestTest extends TestCase
{
    private const SUBJECT_CLASS = PreRouterFastPaths::class;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        putenv('JWT_SECRET=test-secret-for-fastpath-once-test-32b!');
        SignedUrl::resetSharedForTesting();
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        SignedUrl::resetSharedForTesting();
        putenv('JWT_SECRET');
    }

    // ------------------------------------------------------------------
    // Behavioural half: couldHandle() returns the matched arm.
    // ------------------------------------------------------------------

    public function testCouldHandleReturnsTheMatchedAvatarArm(): void
    {
        $arm = PreRouterFastPaths::couldHandle($this->makeRequest('GET', '/api/v1/users/user-1/avatar'));

        $this->assertIsArray($arm);
        $this->assertSame('avatar', $arm['arm']);
        $this->assertSame('/api/v1/users/user-1/avatar', $arm['matches'][0]);
        $this->assertSame('user-1', $arm['matches'][1]);
    }

    public function testCouldHandleReturnsTheMatchedArtworkArm(): void
    {
        $arm = PreRouterFastPaths::couldHandle($this->makeRequest('GET', '/api/v1/artwork/item-9'));

        $this->assertIsArray($arm);
        $this->assertSame('artwork', $arm['arm']);
        $this->assertSame('item-9', $arm['matches'][1]);
    }

    public function testCouldHandleReturnsTheMatchedStreamArmCarryingTheNamedCapture(): void
    {
        $arm = PreRouterFastPaths::couldHandle($this->makeRequest('GET', '/media/7/stream'));

        $this->assertIsArray($arm);
        $this->assertSame('stream', $arm['arm']);
        // The stream arm must carry the NAMED capture the serve path reads
        // ($m['id']) — a positional-only arm would make dispatch re-match.
        $this->assertSame('7', $arm['matches']['id']);
    }

    public function testCouldHandleReturnsTheStreamArmForHeadToo(): void
    {
        $arm = PreRouterFastPaths::couldHandle($this->makeRequest('HEAD', '/media/7/stream'));

        $this->assertIsArray($arm);
        $this->assertSame('stream', $arm['arm']);
    }

    public function testCouldHandleReturnsNullForUnmatchedPathsAndOtherMethods(): void
    {
        $this->assertNull(PreRouterFastPaths::couldHandle($this->makeRequest('GET', '/health')));
        $this->assertNull(PreRouterFastPaths::couldHandle($this->makeRequest('POST', '/media/7/stream')));
        $this->assertNull(PreRouterFastPaths::couldHandle($this->makeRequest('DELETE', '/api/v1/artwork/item-9')));
    }

    public function testDispatchConsumingTheArmServesTheCapturedUserBytes(): void
    {
        // A real avatar stored under user-1; the signed URL keeps the case
        // container-free (no session, so no schedule lookup), exactly like the
        // minted <img> src it serves.
        $tmpAvatar = sys_get_temp_dir() . '/avatar-once-' . bin2hex(random_bytes(8)) . '.jpg';
        imagejpeg(imagecreatetruecolor(64, 64), $tmpAvatar, 85);
        $storageDir = sys_get_temp_dir() . '/avatar-once-storage-' . bin2hex(random_bytes(8));
        mkdir($storageDir, 0755, true);
        $avatarStorage = new AvatarStorage($storageDir);
        $avatarStorage->store('user-1', $tmpAvatar);

        $fastPaths = new PreRouterFastPaths($this->createMock(ArtworkStorage::class), $avatarStorage);

        $signed = SignedUrl::fromEnv()->mint('/api/v1/users/user-1/avatar');
        parse_str((string) parse_url($signed, PHP_URL_QUERY), $parsed);
        $request = $this->makeRequest('GET', '/api/v1/users/user-1/avatar', [
            'exp' => (string) $parsed['exp'],
            'sig' => (string) $parsed['sig'],
        ]);

        $arm = PreRouterFastPaths::couldHandle($request);
        $this->assertIsArray($arm);

        // The arm-driven dispatch must serve the SAME bytes the standalone
        // dispatch serves — the captures are consumed, not re-derived.
        $withArm = $fastPaths->dispatch($request, $arm);
        $withoutArm = $fastPaths->dispatch($this->makeRequest('GET', '/api/v1/users/user-1/avatar', [
            'exp' => (string) $parsed['exp'],
            'sig' => (string) $parsed['sig'],
        ]));

        $this->assertNotNull($withArm);
        $this->assertNotNull($withoutArm);
        $this->assertSame(200, $withArm->statusCode);
        $this->assertSame($withoutArm->statusCode, $withArm->statusCode);
        $this->assertSame($withoutArm->headers, $withArm->headers);

        unlink($tmpAvatar);
        foreach (array_diff(scandir($storageDir), ['.', '..']) as $leftover) {
            unlink($storageDir . '/' . $leftover);
        }
        rmdir($storageDir);
    }

    // ------------------------------------------------------------------
    // Structural half: the once-per-request pattern census. See the class
    // docblock — this is a source-shape proof, not a runtime counter.
    // ------------------------------------------------------------------

    public function testCouldHandleReturnsTheArmRatherThanABool(): void
    {
        $returnType = (new ReflectionMethod(self::SUBJECT_CLASS, 'couldHandle'))->getReturnType();

        $this->assertInstanceOf(\ReflectionNamedType::class, $returnType);
        $this->assertSame('array', $returnType->getName());
        $this->assertTrue($returnType->allowsNull());
    }

    public function testDispatchAcceptsTheMatchedArmAsAnOptionalSecondParameter(): void
    {
        $parameters = (new ReflectionMethod(self::SUBJECT_CLASS, 'dispatch'))->getParameters();

        $this->assertCount(2, $parameters);
        $this->assertSame('arm', $parameters[1]->getName());
        $this->assertTrue($parameters[1]->isOptional());
        $this->assertTrue($parameters[1]->getType()?->allowsNull());
    }

    public function testEachServeMethodAcceptsTheHandedMatchesAsAnOptionalSecondParameter(): void
    {
        foreach (['serveUserAvatar', 'serveArtwork', 'serveMediaStream'] as $method) {
            $parameters = (new ReflectionMethod(self::SUBJECT_CLASS, $method))->getParameters();

            $this->assertCount(2, $parameters, $method . ' must take the handed matches');
            $this->assertSame('matches', $parameters[1]->getName(), $method);
            $this->assertTrue($parameters[1]->isOptional(), $method);
        }
    }

    public function testEachRoutePatternHasExactlyTwoCallSitesOnceForTheGateOnceGuardedInTheArm(): void
    {
        $file = $this->normalizedCodeOf((new ReflectionMethod(self::SUBJECT_CLASS, 'dispatch'))->getFileName());

        foreach (['AVATAR_PATTERN', 'ARTWORK_PATTERN', 'STREAM_PATTERN'] as $pattern) {
            $this->assertSame(
                2,
                substr_count($file, 'preg_match(self::' . $pattern),
                $pattern . ' must be evaluated exactly twice in the file: once by couldHandle(),'
                    . ' once by the serve arm and only when no arm was handed in'
            );
        }
    }

    public function testCouldHandleEvaluatesEachRoutePatternExactlyOnce(): void
    {
        $body = $this->normalizedCodeOfMethod('couldHandle');

        foreach (['AVATAR_PATTERN', 'ARTWORK_PATTERN', 'STREAM_PATTERN'] as $pattern) {
            $this->assertSame(1, substr_count($body, 'preg_match(self::' . $pattern), $pattern);
        }
    }

    public function testTheServeArmsOnlyMatchTheirPatternWhenNoMatchesWereHandedIn(): void
    {
        $guards = [
            'serveUserAvatar' => 'AVATAR_PATTERN',
            'serveArtwork' => 'ARTWORK_PATTERN',
            'serveMediaStream' => 'STREAM_PATTERN',
        ];

        foreach ($guards as $method => $pattern) {
            $body = $this->normalizedCodeOfMethod($method);

            $this->assertStringContainsString(
                'if ($matches === null) { if (preg_match(self::' . $pattern,
                $body,
                $method . ' must run its route pattern ONLY inside the $matches === null guard;'
                    . ' an unguarded match re-introduces the double evaluation (phlix-server-http-068)'
            );
        }
    }

    public function testDispatchRoutesTheArmToItsServeMethodPassingTheCapturesThrough(): void
    {
        $body = $this->normalizedCodeOfMethod('dispatch');

        $this->assertStringContainsString("\$this->serveUserAvatar(\$request, \$arm['matches'])", $body);
        $this->assertStringContainsString("\$this->serveArtwork(\$request, \$arm['matches'])", $body);
        $this->assertStringContainsString("\$this->serveMediaStream(\$request, \$arm['matches'])", $body);
    }

    public function testHttpHandlerPassesTheCouldHandleArmIntoDispatch(): void
    {
        // The census above only becomes a per-request law where the gate and
        // the serve actually meet — the Workerman pipeline. Pin the hand-off.
        $handler = (new ReflectionMethod(\Phlix\Server\Workerman\HttpHandler::class, '__invoke'))->getFileName();
        $code = $this->normalizedCodeOf($handler);

        $this->assertStringContainsString('PreRouterFastPaths::couldHandle($request)', $code);
        $this->assertStringContainsString('dispatch($request, $fastArm)', $code);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @param array<string, string> $get
     */
    private function makeRequest(string $method, string $path, array $get = []): Request
    {
        $queryString = $get !== [] ? '?' . http_build_query($get) : '';
        $requestLine = "{$method} {$path}{$queryString} HTTP/1.1\r\nHost: localhost\r\n\r\n";

        return Request::fromWorkerman(new WorkermanRequest($requestLine));
    }

    /**
     * The method's source, comments removed and whitespace run-collapsed.
     * STRUCTURAL helper — see the class docblock for what it can and cannot
     * certify.
     */
    private function normalizedCodeOfMethod(string $method): string
    {
        $reflection = new ReflectionMethod(self::SUBJECT_CLASS, $method);
        $lines = file((string) $reflection->getFileName());
        $this->assertIsArray($lines);

        $body = implode('', array_slice(
            $lines,
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1
        ));

        return $this->normalizedCode($body);
    }

    private function normalizedCodeOf(string $file): string
    {
        $code = file_get_contents($file);
        $this->assertIsString($code);

        return $this->normalizedCode($code);
    }

    private function normalizedCode(string $source): string
    {
        $kept = '';
        foreach (\PhpToken::tokenize($source) as $token) {
            if ($token->id === T_COMMENT || $token->id === T_DOC_COMMENT) {
                continue;
            }
            $kept .= $token->text;
        }

        return (string) preg_replace('/\s+/', ' ', $kept);
    }
}
