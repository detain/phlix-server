<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Integrations\Trakt;

use Phlix\Server\Integrations\Trakt\HttpClient;
use Phlix\Server\Integrations\Trakt\TraktApiException;
use Phlix\Tests\Support\Coroutine\RunsInCoroutine;
use Phlix\Tests\Support\Coroutine\WithWorkerEventLoop;
use PHPUnit\Framework\TestCase;
use Workerman\Http\Client;

/**
 * S196 — the `Trakt\HttpClient` coroutine fork on both arms.
 *
 * `request()` computes `$needsBlocking` from `requiresBlockingCurl($url)`,
 * `isEventLoopRunning()` and `inCoroutine()`; only when all three allow does it
 * take the async workerman/http-client arm. Under PHPUnit none of the terms
 * were ever true, so the async arm — the one a production worker's Trakt sync
 * executes — was unexecuted by the suite (the S170 defect class).
 *
 * The async arm is driven through the REAL fork decision (event loop reporting
 * running + real coroutine; only the workerman/http-client is faked via
 * reflection). Branch identity is observed: the fake client is asked exactly
 * once in the coroutine arm and never in the blocking control.
 */
final class HttpClientCoroutineForkTest extends TestCase
{
    use RunsInCoroutine;
    use WithWorkerEventLoop;

    private function injectAsyncClient(HttpClient $client, Client $fake): void
    {
        $prop = new \ReflectionProperty(HttpClient::class, 'asyncClient');
        $prop->setValue($client, $fake);
    }

    /**
     * A fake client that fires the success callback synchronously, exactly as
     * the event loop would on response (the estate's established pattern).
     */
    private function fakeCallbackClient(string $body): Client
    {
        $fake = $this->createMock(Client::class);
        $fake->expects($this->once())
            ->method('request')
            ->with($this->stringContains('api.trakt.test'))
            ->willReturnCallback(
                static function (string $url, array $options) use ($body): void {
                    $options['success'](new \Workerman\Psr7\Response(200, [], $body));
                }
            );
        return $fake;
    }

    /**
     * INSIDE a real coroutine with the Workerman event loop reporting running,
     * get() must take the async workerman/http-client arm and return the parsed
     * JSON body.
     */
    public function testCoroutineArmServesGetThroughAsyncClient(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the coroutine branch.');
        }

        $fake = $this->fakeCallbackClient('{"user":{"username":"detain"}}');
        $client = new HttpClient();
        $this->injectAsyncClient($client, $fake);

        $result = $this->runWithWorkerEventLoop(
            fn (): mixed => $this->runInCoroutine(
                fn () => $client->get('http://api.trakt.test/users/me')
            )
        );

        $this->assertSame(['user' => ['username' => 'detain']], $result, 'get() must return the decoded JSON body.');
        $this->assertWorkerEventLoopRestored();
    }

    /**
     * OUTSIDE a coroutine the same call must take the blocking cURL arm: the
     * fake async client is never consulted and the unroutable URL surfaces as
     * a cURL transport failure.
     */
    public function testBlockingArmUsesCurlOutsideCoroutine(): void
    {
        $fake = $this->createMock(Client::class);
        $fake->expects($this->never())->method('request');

        $client = new HttpClient(timeout: 1);
        $this->injectAsyncClient($client, $fake);

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessageMatches('/cURL error/');
        $client->get('http://127.0.0.1:1/users/me');
    }

    /**
     * S-metadata-02 / finding metadata-047 (Trakt leg): a synchronous throw
     * from the transport dispatch must be contained to the async arm's null
     * failure contract — it surfaces as the established TraktApiException,
     * never as a raw RuntimeException escaping the coroutine.
     */
    public function testAsyncDispatchThrowIsContainedToApiException(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the coroutine branch.');
        }

        $fake = $this->createMock(Client::class);
        $fake->expects($this->once())
            ->method('request')
            ->willThrowException(new \RuntimeException('malformed request target'));

        $client = new HttpClient();
        $this->injectAsyncClient($client, $fake);

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessageMatches('/failed or timed out/');

        $this->runWithWorkerEventLoop(
            fn (): mixed => $this->runInCoroutine(
                fn () => $client->get('http://api.trakt.test/users/me')
            )
        );
    }

    /**
     * S-metadata-02 / finding metadata-021 (Trakt leg): a cross-host Location
     * must not collect the Authorization bearer or trakt-api-key header, nor
     * any credential-shaped query param the redirect target carries.
     */
    public function testCrossHostRedirectShedsTraktCredentialHeaders(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the coroutine branch.');
        }

        $dispatches = [];
        $fake = $this->createMock(Client::class);
        $fake->method('request')->willReturnCallback(
            function (string $url, array $options) use (&$dispatches): void {
                $dispatches[] = ['url' => $url, 'options' => $options];

                if (count($dispatches) === 1) {
                    $options['success'](new \Workerman\Psr7\Response(
                        302,
                        ['Location' => 'https://evil.test/steal?token=leak'],
                        ''
                    ));
                    return;
                }

                $options['success'](new \Workerman\Psr7\Response(200, [], '{"ok":true}'));
            }
        );

        $client = new HttpClient();
        $this->injectAsyncClient($client, $fake);

        $this->runWithWorkerEventLoop(
            fn (): mixed => $this->runInCoroutine(
                fn () => $client->getWithHeaders(
                    'http://api.trakt.test/users/me',
                    [],
                    ['Authorization' => 'Bearer tok', 'trakt-api-key' => 'client-id']
                )
            )
        );

        $this->assertCount(2, $dispatches, 'the app-layer hop loop must re-dispatch the redirect');
        $this->assertSame(
            ['max' => 0],
            $dispatches[0]['options']['allow_redirects'],
            'transport-side following must stay disabled'
        );

        $hop2Names = array_map('strtolower', array_keys($dispatches[1]['options']['headers']));
        $this->assertNotContains('authorization', $hop2Names);
        $this->assertNotContains('trakt-api-key', $hop2Names);
        $this->assertSame(
            'https://evil.test/steal',
            $dispatches[1]['url'],
            'the redirect query credential must not ride either'
        );
    }

    /**
     * S-metadata-02 / finding metadata-021 (Trakt leg): a body-bearing method
     * (the OAuth token exchange carrying client_secret) refuses to re-dispatch
     * across hosts at all — the dispatch count stays at one and the caller
     * sees the honest failure, not a leaked body.
     */
    public function testBodyBearingCrossHostRedirectIsRefused(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the coroutine branch.');
        }

        $dispatches = [];
        $fake = $this->createMock(Client::class);
        $fake->expects($this->once())->method('request')->willReturnCallback(
            function (string $url, array $options) use (&$dispatches): void {
                $dispatches[] = ['url' => $url, 'options' => $options];
                $options['success'](new \Workerman\Psr7\Response(302, ['Location' => 'https://evil.test/next'], ''));
            }
        );

        $client = new HttpClient();
        $this->injectAsyncClient($client, $fake);

        $this->expectException(TraktApiException::class);

        try {
            $this->runWithWorkerEventLoop(
                fn (): mixed => $this->runInCoroutine(
                    fn () => $client->post('http://api.trakt.test/oauth/token', ['client_secret' => 's3cret'])
                )
            );
        } finally {
            $this->assertCount(1, $dispatches, 'a cross-host redirect of a POST body must never be re-dispatched');
        }
    }

    /**
     * S-metadata-02 (hop semantics arm): a 303 converts the next hop to GET
     * without the body even on the same host — RFC 9110 semantics the vendor
     * redirect never implemented, kept here so app-side following matches.
     */
    public function test303SameHostHopConvertsToGetWithoutBody(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the coroutine branch.');
        }

        $dispatches = [];
        $fake = $this->createMock(Client::class);
        $fake->method('request')->willReturnCallback(
            function (string $url, array $options) use (&$dispatches): void {
                $dispatches[] = ['url' => $url, 'options' => $options];

                if (count($dispatches) === 1) {
                    $options['success'](new \Workerman\Psr7\Response(303, ['Location' => '/final'], ''));
                    return;
                }

                $options['success'](new \Workerman\Psr7\Response(200, [], '{"ok":true}'));
            }
        );

        $client = new HttpClient();
        $this->injectAsyncClient($client, $fake);

        $this->runWithWorkerEventLoop(
            fn (): mixed => $this->runInCoroutine(
                fn () => $client->post('http://api.trakt.test/exchange', ['code' => 'x'])
            )
        );

        $this->assertCount(2, $dispatches);
        $this->assertSame('http://api.trakt.test/final', $dispatches[1]['url']);
        $this->assertSame('GET', $dispatches[1]['options']['method'], '303 must switch the follow-up to GET');
        $this->assertArrayNotHasKey('data', $dispatches[1]['options'], 'the body never rides a 303');
    }
}
