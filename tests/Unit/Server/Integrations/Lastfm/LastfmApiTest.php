<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Integrations\Lastfm;

use PHPUnit\Framework\TestCase;
use Phlix\Server\Integrations\Lastfm\LastfmApi;

/**
 * Unit tests for {@see LastfmApi}.
 *
 *
 * @package Phlix\Tests\Unit\Server\Integrations\Lastfm
 * @since 0.15.0
 */
final class LastfmApiTest extends TestCase
{
    /**
     * Worked example from the Last.fm Web Service authentication docs:
     * the api_sig is the MD5 of the alphabetically-sorted concatenation
     * of (key . value) for every parameter except `format`/`callback`,
     * followed by the shared secret.
     */
    public function testBuildApiSigMatchesLastfmWorkedExample(): void
    {
        $api = new LastfmApi('xxxxxxxxxx', 'mysecret');

        // Parameters from the Last.fm docs sample (sorted: api_key, method, token).
        $params = [
            'method'  => 'auth.getSession',
            'api_key' => 'xxxxxxxxxx',
            'token'   => 'xxxxxxxxxxxxxxx',
        ];

        $expected = md5('api_keyxxxxxxxxxxmethodauth.getSessiontokenxxxxxxxxxxxxxxxmysecret');
        $this->assertSame($expected, $api->buildApiSig($params));
    }

    public function testBuildApiSigSkipsFormatAndCallback(): void
    {
        $api = new LastfmApi('k', 's');
        $params = ['method' => 'm', 'api_key' => 'k', 'format' => 'json', 'callback' => 'cb', 'extra' => 'e'];
        $expected = md5('api_keykextraemethodms');
        $this->assertSame($expected, $api->buildApiSig($params));
    }

    public function testGetSessionReturnsSessionKeyAndUsernameOnSuccess(): void
    {
        $api = $this->apiWith(200, json_encode([
            'session' => ['key' => 'SESSION_KEY', 'name' => 'rj'],
        ]));
        $session = $api->getSession('TOKEN');
        $this->assertNotNull($session);
        $this->assertSame('SESSION_KEY', $session['session_key']);
        $this->assertSame('rj', $session['username']);
    }

    public function testGetSessionReturnsNullOnHttpError(): void
    {
        $api = $this->apiWith(403, json_encode(['error' => 14, 'message' => 'Unauthorized Token']));
        $this->assertNull($api->getSession('BAD_TOKEN'));
    }

    public function testGetSessionReturnsNullOnUnparseableBody(): void
    {
        $api = $this->apiWith(200, 'not-json');
        $this->assertNull($api->getSession('TOKEN'));
    }

    public function testUpdateNowPlayingReturnsTrueOn200(): void
    {
        $api = $this->apiWith(200, json_encode([
            'nowplaying' => ['track' => ['#text' => 'Song'], 'artist' => ['#text' => 'Artist']],
        ]));
        $this->assertTrue($api->updateNowPlaying('SK', 'Song', 'Artist'));
    }

    public function testUpdateNowPlayingReturnsFalseOnApiError(): void
    {
        $api = $this->apiWith(200, json_encode(['error' => 9, 'message' => 'Invalid session key']));
        $this->assertFalse($api->updateNowPlaying('SK', 'Song', 'Artist'));
    }

    public function testScrobbleReturnsTrueOn200(): void
    {
        $api = $this->apiWith(200, json_encode([
            'scrobbles' => ['scrobble' => ['track' => ['#text' => 'Song']]],
        ]));
        $this->assertTrue($api->scrobble('SK', 'Song', 'Artist', 'Album', 1700000000));
    }

    public function testScrobbleReturnsFalseOn500(): void
    {
        $api = $this->apiWith(500, '');
        $this->assertFalse($api->scrobble('SK', 'Song', 'Artist'));
    }

    public function testScrobbleIncludesSortedSignatureAndTimestamp(): void
    {
        $captured = ['url' => '', 'body' => ''];
        $http = function (string $url, string $body) use (&$captured) {
            $captured['url'] = $url;
            $captured['body'] = $body;
            return ['status' => 200, 'body' => '{"scrobbles":{}}'];
        };
        $api = new LastfmApi('K', 'S', null, $http);
        $api->scrobble('SK', 'Song', 'Artist', 'Album', 1700000000);

        parse_str($captured['body'], $parsed);
        $this->assertSame('track.scrobble', $parsed['method'] ?? null);
        $this->assertSame('Song', $parsed['track'] ?? null);
        $this->assertSame('Artist', $parsed['artist'] ?? null);
        $this->assertSame('Album', $parsed['album'] ?? null);
        $this->assertSame('1700000000', $parsed['timestamp'] ?? null);
        $this->assertSame('json', $parsed['format'] ?? null);
        $expectedSig = md5(
            'albumAlbumapi_keyKartistArtistmethodtrack.scrobbleskSKtimestamp1700000000trackSongS'
        );
        $this->assertSame($expectedSig, $parsed['api_sig'] ?? null);
    }

    /**
     * Build a LastfmApi backed by a stubbed HTTP runner.
     */
    private function apiWith(int $status, string|false $body): LastfmApi
    {
        $http = static function () use ($status, $body): array {
            return ['status' => $status, 'body' => is_string($body) ? $body : ''];
        };
        return new LastfmApi('API_KEY', 'SHARED_SECRET', null, $http);
    }

    /**
     * Build a LastfmApi over a queue of stubbed responses; each API call
     * pops the next entry (an empty queue answers a clean 200 `{}`).
     *
     * @param list<array{status: int, body: string}> $responses
     */
    private function apiQueue(array $responses): LastfmApi
    {
        $http = static function () use (&$responses): array {
            $next = array_shift($responses);

            return $next ?? ['status' => 200, 'body' => '{}'];
        };
        return new LastfmApi('API_KEY', 'SHARED_SECRET', null, $http);
    }

    public function testError8TakesTheThrottleArmAndLatchesThrottled(): void
    {
        $api = $this->apiWith(200, '{"error":8,"message":"Operation failed - try again later"}');

        $this->assertFalse($api->scrobble('SK', 'Song', 'Artist'));
        $this->assertTrue($api->isThrottled());
        $this->assertFalse($api->isSessionDisconnected());
        $this->assertSame([LastfmApi::ERROR_CLASS_THROTTLE => 1], $api->getErrorCountsByClass());
    }

    public function testError6SharesTheThrottleArm(): void
    {
        $api = $this->apiWith(200, '{"error":6,"message":"Resource temporarily unavailable"}');

        $this->assertFalse($api->updateNowPlaying('SK', 'Song', 'Artist'));
        $this->assertTrue($api->isThrottled());
        $this->assertFalse($api->isSessionDisconnected());
        $this->assertSame([LastfmApi::ERROR_CLASS_THROTTLE => 1], $api->getErrorCountsByClass());
    }

    public function testError17FlipsTheSessionDisconnectedState(): void
    {
        $api = $this->apiWith(200, '{"error":17,"message":"Invalid session key - Please re-authenticate"}');

        $this->assertFalse($api->updateNowPlaying('SK', 'Song', 'Artist'));
        $this->assertTrue($api->isSessionDisconnected());
        $this->assertFalse($api->isThrottled());
        $this->assertSame([LastfmApi::ERROR_CLASS_SESSION_REVOKED => 1], $api->getErrorCountsByClass());
    }

    public function testError29SharesTheSessionArm(): void
    {
        $api = $this->apiWith(200, '{"error":29,"message":"Invalid session key"}');

        $this->assertFalse($api->scrobble('SK', 'Song', 'Artist'));
        $this->assertTrue($api->isSessionDisconnected());
        $this->assertFalse($api->isThrottled());
        $this->assertSame([LastfmApi::ERROR_CLASS_SESSION_REVOKED => 1], $api->getErrorCountsByClass());
    }

    public function testError10TakesTheOfflineArmWithoutLatchingAnything(): void
    {
        $api = $this->apiWith(200, '{"error":10,"message":"Service offline"}');

        $this->assertFalse($api->scrobble('SK', 'Song', 'Artist'));
        $this->assertFalse($api->isThrottled());
        $this->assertFalse($api->isSessionDisconnected());
        $this->assertSame([LastfmApi::ERROR_CLASS_OFFLINE => 1], $api->getErrorCountsByClass());
    }

    public function testUnclassifiedErrorTakesTheOtherArm(): void
    {
        $api = $this->apiWith(200, '{"error":9,"message":"Invalid resource code specified"}');

        $this->assertFalse($api->scrobble('SK', 'Song', 'Artist'));
        $this->assertFalse($api->isThrottled());
        $this->assertFalse($api->isSessionDisconnected());
        $this->assertSame([LastfmApi::ERROR_CLASS_OTHER => 1], $api->getErrorCountsByClass());
    }

    /**
     * Acceptance pin: 8, 17, 29 and 10 each land in their own arm. The
     * matrix asserts class plus both latches per code on fresh instances
     * so no arm can absorb another code without reddening.
     */
    public function testTheFourPinnedCodesTakeDistinctArms(): void
    {
        $table = [
            8 => [LastfmApi::ERROR_CLASS_THROTTLE, true, false],
            17 => [LastfmApi::ERROR_CLASS_SESSION_REVOKED, false, true],
            29 => [LastfmApi::ERROR_CLASS_SESSION_REVOKED, false, true],
            10 => [LastfmApi::ERROR_CLASS_OFFLINE, false, false],
        ];

        foreach ($table as $code => $expect) {
            $api = $this->apiWith(200, '{"error":' . $code . ',"message":"pinned"}');

            $this->assertFalse(
                $api->scrobble('SK', 'Song', 'Artist'),
                'error ' . $code . ' must not report success'
            );
            $this->assertSame(
                [$expect[0] => 1],
                $api->getErrorCountsByClass(),
                'error ' . $code . ' class'
            );
            $this->assertSame($expect[1], $api->isThrottled(), 'error ' . $code . ' throttle latch');
            $this->assertSame(
                $expect[2],
                $api->isSessionDisconnected(),
                'error ' . $code . ' session latch'
            );
        }
    }

    public function testCleanSuccessClearsLatchesWhileCountersPersist(): void
    {
        $api = $this->apiQueue([
            ['status' => 200, 'body' => '{"error":17,"message":"Invalid session key"}'],
            ['status' => 200, 'body' => '{"scrobbles":{}}'],
        ]);

        $this->assertFalse($api->updateNowPlaying('SK', 'Song', 'Artist'));
        $this->assertTrue($api->isSessionDisconnected());

        $this->assertTrue($api->scrobble('SK', 'Next', 'Artist'));
        $this->assertFalse($api->isSessionDisconnected());
        $this->assertSame([LastfmApi::ERROR_CLASS_SESSION_REVOKED => 1], $api->getErrorCountsByClass());
    }

    public function testReauthViaGetSessionClearsTheDisconnectedState(): void
    {
        $api = $this->apiQueue([
            ['status' => 200, 'body' => '{"error":29,"message":"Invalid session key"}'],
            ['status' => 200, 'body' => '{"session":{"key":"FRESH","name":"rj"}}'],
        ]);

        $this->assertFalse($api->scrobble('SK', 'Song', 'Artist'));
        $this->assertTrue($api->isSessionDisconnected());

        $this->assertSame(
            ['session_key' => 'FRESH', 'username' => 'rj'],
            $api->getSession('TOKEN')
        );
        $this->assertFalse($api->isSessionDisconnected());
    }

    public function testNon2xxStatusIsNotClassifiedFromTheBody(): void
    {
        $api = $this->apiWith(403, '{"error":17,"message":"Unauthorized Token"}');

        $this->assertNull($api->getSession('BAD_TOKEN'));
        $this->assertSame([], $api->getErrorCountsByClass());
        $this->assertFalse($api->isThrottled());
        $this->assertFalse($api->isSessionDisconnected());
    }

    /**
     * Source pin for the register entry (docs/dev/BLOCKING_IO_EXCEPTIONS
     * .md, Exception 17): the default HTTP runner keeps its declared
     * bounded stream POST — timeout 10 plus ignore_errors, @-suppressed
     * read, and NO ssl section (TLS rides the PHP default verify-peer
     * posture). Edit any literal and this reddens; re-measure and update
     * the register entry when it does.
     */
    public function testTheDefaultHttpRunnerDeclaresTheBoundedStreamTimeout(): void
    {
        $src = file_get_contents(
            __DIR__ . '/../../../../../src/Server/Integrations/Lastfm/LastfmApi.php'
        );
        $this->assertIsString($src);
        $this->assertStringContainsString("'timeout' => 10", $src);
        $this->assertStringContainsString("'ignore_errors' => true", $src);
        $this->assertStringContainsString('@file_get_contents', $src);
        $this->assertStringNotContainsString("'ssl'", $src);
    }

    /**
     * metadata-011: the group-wide response-size cap is pinned to the estate
     * precedent (phlix-shared TrashGuidesProvider MAX_RESPONSE_BYTES), and the
     * default stream transport itself must bound the read (maxlen argument) —
     * not just reject the payload after an unbounded fetch.
     */
    public function testResponseSizeCapMatchesTheEstatePrecedentAndBoundsTheRead(): void
    {
        $cap = (new \ReflectionClassConstant(LastfmApi::class, 'MAX_RESPONSE_BYTES'))->getValue();
        $this->assertSame(33_554_432, $cap);

        $src = file_get_contents(
            __DIR__ . '/../../../../../src/Server/Integrations/Lastfm/LastfmApi.php'
        );
        $this->assertIsString($src);
        $this->assertStringContainsString(
            'self::MAX_RESPONSE_BYTES + 1',
            $src,
            'the default transport must read at most cap+1 bytes, not the whole wire'
        );
    }

    /**
     * metadata-011: an oversized 2xx body is refused as a transport-classified
     * outcome (null) BEFORE the JSON decoder and BEFORE the error-posture
     * latches. The loud fixture is deliberately a VALID session payload, and a
     * throttle posture is pre-latched by a first small call: stripping the cap
     * guard would make getSession() decode the session AND noteBodyOutcome()
     * clear the latch/tally, reddening every leg below (r1 ISSUE 1 — the
     * previous key-less body passed identically in both worlds and was
     * retired for that). An upstream that merely talks too loud must never be
     * read as success, and never as an API error family either.
     */
    public function testOversizedBodyIsRefusedWithoutDecodingOrPosture(): void
    {
        $small = '{"error":8,"message":"Operation now limit exceeded"}';
        // A perfectly decodable success body, padded well past the 64-byte
        // seam. With the guard stripped this is exactly what getSession()
        // would return — ['session_key' => 'K', 'username' => 'N'] — so the
        // assertNull below is a real conviction, not a coincidence.
        $loud = json_encode(['session' => ['key' => 'K', 'name' => 'N', 'u' => str_repeat('x', 60)]]);
        $this->assertIsString($loud);
        $this->assertGreaterThan(64, strlen($loud));

        $calls = 0;
        $http = static function () use (&$calls, $small, $loud): array {
            return ['status' => 200, 'body' => $calls++ === 0 ? $small : $loud];
        };

        $api = new class ('API_KEY', 'SHARED_SECRET', null, $http) extends LastfmApi {
            #[\Override]
            protected function maxResponseBytes(): int
            {
                return 64;
            }
        };

        // Pre-latch the throttle posture on a small in-body error (6/8 family).
        $this->assertFalse($api->scrobble('SK', 'Song', 'Artist'));
        $this->assertTrue($api->isThrottled());

        // The oversized loud body is refused before decode: no session, and
        // the latch/tally are left exactly where the throttle call set them.
        $this->assertNull($api->getSession('TOKEN'), 'an oversized body must never decode into a session');
        $this->assertTrue($api->isThrottled(), 'the cap refusal must not reach noteBodyOutcome()');
        $this->assertSame(
            [LastfmApi::ERROR_CLASS_THROTTLE => 1],
            $api->getErrorCountsByClass(),
            'the cap must never reach noteBodyOutcome()'
        );
        $this->assertFalse($api->isSessionDisconnected());
        $this->assertSame(2, $calls, 'both legs run through the same transport seam');
    }
}
