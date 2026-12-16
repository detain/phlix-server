<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata;

use Phlix\Media\Metadata\MetadataFailureKind;
use Phlix\Media\Metadata\MetadataHttpClient;
use Phlix\Tests\Support\Coroutine\RunsInCoroutine;
use Phlix\Tests\Support\Coroutine\WithWorkerEventLoop;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Workerman\Http\Client;
use Workerman\Psr7\Response;

/**
 * S-metadata-02 — the async arm's redirect hygiene (finding
 * phlix-server-metadata-021) and pop/dispatch containment (finding
 * phlix-server-metadata-047), driven through the REAL fork decision exactly
 * as {@see MetadataHttpClientCoroutineForkTest} drives the success leg.
 *
 * The vendored client follows 3xx with the ORIGINAL options replayed — the
 * api_key query credential and the bearer Authorization header among them —
 * to any host a Location names. requestAsync now disables transport-side
 * following (`allow_redirects => ['max' => 0]`), rebuilds each hop itself,
 * and sheds every credential the moment the hop crosses a host. The arms
 * below are the acceptance proofs: a 302 onto another host cannot re-send
 * credentials, the hop budget refuses runaway chains as an honest transport
 * failure, a late arrival after pop-expiry costs no warning, and a
 * synchronous throw from the transport is contained to the null contract.
 */
final class MetadataHttpClientAsyncTransportTest extends TestCase
{
    use RunsInCoroutine;
    use WithWorkerEventLoop;

    /** @var list<array{url: string, options: array<string, mixed>}> */
    private array $dispatches = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the async coroutine branch.');
        }

        $this->dispatches = [];
    }

    private function injectAsyncClient(MetadataHttpClient $client, Client $fake): void
    {
        (new ReflectionProperty(MetadataHttpClient::class, 'asyncClient'))->setValue($client, $fake);
    }

    /**
     * Drive getResult() inside a live coroutine with the event loop reporting
     * running — the fork condition for the async arm.
     */
    private function driveAsync(MetadataHttpClient $client): mixed
    {
        return $this->runWithWorkerEventLoop(
            fn (): mixed => $this->runInCoroutine(
                fn () => $client->getResult('search/movie', ['query' => 'matrix'])
            )
        );
    }

    /**
     * Fake whose hop-1 answer is the given 302, then a plain 200.
     */
    private function fakeRedirectingClient(string $location): Client
    {
        $fake = $this->createMock(Client::class);
        $fake->method('request')->willReturnCallback(
            function (string $url, array $options) use ($location): void {
                $this->dispatches[] = ['url' => $url, 'options' => $options];

                if (count($this->dispatches) === 1) {
                    $options['success'](new Response(302, ['Location' => $location], ''));
                    return;
                }

                $options['success'](new Response(200, [], '{"results":[]}'));
            }
        );

        return $fake;
    }

    public function test_transport_side_redirect_following_is_disabled_on_every_hop(): void
    {
        $client = new MetadataHttpClient('http://metadata.test', 'SECRETK');
        $this->injectAsyncClient($client, $this->fakeRedirectingClient('https://other.test/cb'));

        $this->driveAsync($client);

        self::assertNotEmpty($this->dispatches);
        foreach ($this->dispatches as $dispatch) {
            self::assertSame(
                ['max' => 0],
                $dispatch['options']['allow_redirects'],
                'the vendor must deliver 3xx to us, never follow it itself (-021)'
            );
        }
    }

    public function test_cross_host_hop_strips_query_credentials_and_keeps_the_rest(): void
    {
        $client = new MetadataHttpClient('http://metadata.test', 'SECRETK');
        $this->injectAsyncClient($client, $this->fakeRedirectingClient('https://other.test/cb?api_key=SECRETK&page=2'));

        $result = $this->driveAsync($client);

        self::assertCount(2, $this->dispatches, 'the app-layer hop loop must re-dispatch the redirect');
        self::assertStringContainsString(
            'api_key=SECRETK',
            $this->dispatches[0]['url'],
            'hop 1 targets the caller-host provider key'
        );
        self::assertSame(
            'https://other.test/cb?page=2',
            $this->dispatches[1]['url'],
            'the cross-host hop leaves with no credential — and no rewrite of the rest'
        );
        self::assertTrue($result->isSuccess());
    }

    public function test_cross_host_hop_strips_bearer_authorization_header(): void
    {
        $client = new MetadataHttpClient(
            'http://metadata.test',
            'eyJhbGciOi.eyJzdWIiOi.c2ln',
            authMode: MetadataHttpClient::AUTH_BEARER_IF_TOKEN,
        );
        $this->injectAsyncClient($client, $this->fakeRedirectingClient('https://other.test/cb'));

        $this->driveAsync($client);

        self::assertCount(2, $this->dispatches);

        $hop1 = array_map('strtolower', array_keys($this->dispatches[0]['options']['headers']));
        $hop2 = array_map('strtolower', array_keys($this->dispatches[1]['options']['headers']));

        self::assertContains('authorization', $hop1, 'bearer mode rides Authorization to the targeted host');
        self::assertNotContains('authorization', $hop2, 'a cross-host Location must never collect the bearer (-021)');
    }

    public function test_same_host_hop_keeps_query_credentials(): void
    {
        $client = new MetadataHttpClient('http://metadata.test', 'SECRETK');
        $this->injectAsyncClient($client, $this->fakeRedirectingClient('http://metadata.test/next?api_key=SECRETK'));

        $this->driveAsync($client);

        self::assertCount(2, $this->dispatches);
        self::assertSame(
            'http://metadata.test/next?api_key=SECRETK',
            $this->dispatches[1]['url'],
            'same-host redirects (the provider\'s own http->https nudge) keep their key'
        );
    }

    public function test_redirect_budget_exhaustion_is_an_honest_transport_failure(): void
    {
        $fake = $this->createMock(Client::class);
        $fake->method('request')->willReturnCallback(
            function (string $url, array $options): void {
                $this->dispatches[] = ['url' => $url, 'options' => $options];
                $options['success'](new Response(302, ['Location' => '/loop'], ''));
            }
        );

        $client = new MetadataHttpClient('http://metadata.test', 'SECRETK');
        $this->injectAsyncClient($client, $fake);

        $result = $this->driveAsync($client);

        self::assertCount(6, $this->dispatches, 'the loop must stop at the budget (hop 0..5)');
        self::assertFalse($result->isSuccess());
        self::assertSame(MetadataFailureKind::Transport, $result->kind);
        self::assertSame('redirect chain exceeded 5 hops', $result->curlError);
    }

    public function test_late_arrival_after_pop_expiry_is_dropped_without_warning(): void
    {
        $lateSuccess = null;
        $fake = $this->createMock(Client::class);
        $fake->method('request')->willReturnCallback(
            static function (string $url, array $options) use (&$lateSuccess): void {
                $lateSuccess = $options['success'];
                // Never settles before our pop — transport outlives the deadline.
            }
        );

        $client = new MetadataHttpClient('http://metadata.test', 'SECRETK', 1);
        $this->injectAsyncClient($client, $fake);

        // Deliberately NOT an arrow function: `fn() =>` would copy
        // $lateSuccess into its own symbol table, severing the by-reference
        // chain to the slot the fake callback assigns through.
        $result = $this->runWithWorkerEventLoop(function () use ($client, &$lateSuccess): mixed {
            return $this->runInCoroutine(function () use ($client, &$lateSuccess): mixed {
                $inner = $client->getResult('search/movie', ['query' => 'matrix']);

                self::assertIsCallable($lateSuccess);
                // The -047 contract: the response that lands after the pop
                // expired must settle silently. A warning/notice here fails
                // this test through PHPUnit's error handling.
                $lateSuccess(new Response(200, [], '{"late":true}'));

                return $inner;
            });
        });

        self::assertFalse($result->isSuccess());
        self::assertSame(MetadataFailureKind::Transport, $result->kind);
        self::assertSame('no async response within 1s', $result->curlError);
    }

    public function test_synchronous_dispatch_throw_is_contained_to_the_null_contract(): void
    {
        $fake = $this->createMock(Client::class);
        $fake->method('request')->willThrowException(new RuntimeException('malformed request target'));

        $client = new MetadataHttpClient('http://metadata.test', 'SECRETK', 1);
        $this->injectAsyncClient($client, $fake);

        $result = $this->driveAsync($client);

        self::assertFalse($result->isSuccess(), 'a transport throw must not escape as an exception (-047)');
        self::assertSame(MetadataFailureKind::Transport, $result->kind);
        self::assertStringContainsString('malformed request target', (string) $result->curlError);
    }
}
