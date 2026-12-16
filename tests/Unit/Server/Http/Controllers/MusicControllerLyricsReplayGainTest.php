<?php

/**
 * Phlix media server component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Media\Music\MusicLibraryService;
use Phlix\Server\Http\Controllers\MusicController;
use Phlix\Server\Http\Request;
use Phlix\Session\SessionManager;

/**
 * S035b: the music track DTO carries the raw ReplayGain dB values and a
 * lyrics-presence flag, and GET /api/v1/music/{id}/lyrics serves the stored
 * lyric text on its own surface.
 *
 * Rows here are fake joined `music_*` rows exactly as Workerman\MySQL hands
 * them through {@see MusicLibraryService} (the DOUBLE columns from migration
 * 139 arrive as numeric strings under emulated prepares). The proof that the
 * scan EXTRACTS and PERSISTS those columns lives in migration 139 and
 * {@see \Phlix\Tests\Unit\Media\Music\MusicScanLyricsReplayGainTest} (part 1);
 * this file pins only the HTTP-facing contract part 1 deferred to 35b: key
 * uniformity on every formatTrack surface, the gain-narrowing family, the
 * has_lyrics/route agreement law, and byte-ident error envelopes (zero new
 * wire codes).
 */
class MusicControllerLyricsReplayGainTest extends TestCase
{
    private MusicController $controller;
    /** @var MusicLibraryService&MockObject */
    private MusicLibraryService $musicLibrary;
    /** @var SessionManager&MockObject */
    private SessionManager $sessionManager;

    #[\Override]
    protected function setUp(): void
    {
        $this->musicLibrary = $this->createMock(MusicLibraryService::class);
        $this->sessionManager = $this->createMock(SessionManager::class);

        $this->controller = new MusicController(
            $this->musicLibrary,
            $this->sessionManager
        );
    }

    /**
     * One joined track row as the service returns it; the S035b columns are
     * opt-in so absent-key regression cases can reuse the same builder.
     *
     * @param array<string, mixed> $s035bKeys lyrics / replay_gain_* overrides
     * @return array<string, mixed>
     */
    private function trackRow(array $s035bKeys = []): array
    {
        return $s035bKeys + [
            'id' => 4242,
            'media_item_id' => 'track-42',
            'album_id' => 7,
            'artist_id' => 3,
            'title' => 'Real Track Title',
            'track_number' => 1,
            'disc_number' => 1,
            'duration_secs' => 245,
            'artist_name' => 'Real Artist',
            'album_name' => 'Real Album',
            'album_year' => 2020,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getTrackDto(array $row): array
    {
        $this->musicLibrary->method('findTrackByMediaItemId')->willReturn($row);

        /** @var array{track: array<string, mixed>} $body */
        $body = json_decode(
            $this->controller->getTrack(new Request(), ['id' => 'track-42'])->body,
            true
        );

        return $body['track'];
    }

    #[Test]
    public function testTrackDtoCarriesRawGainAndLyricsPresence(): void
    {
        $dto = $this->getTrackDto($this->trackRow([
            'lyrics' => "[00:01.00]first line\n[00:02.00]second line",
            'replay_gain_track' => '-8.42',
            'replay_gain_album' => '1.50',
        ]));

        $this->assertSame(-8.42, $dto['replay_gain_track']);
        $this->assertSame(1.5, $dto['replay_gain_album']);
        $this->assertTrue($dto['has_lyrics']);
    }

    #[Test]
    public function testTrackDtoKeysAreUniformWhenS035bColumnsAbsent(): void
    {
        // Pre-139 fake rows (and any service seam that omits the keys) must
        // still produce the SAME DTO shape — clients never branch on presence.
        $dto = $this->getTrackDto($this->trackRow());

        $this->assertArrayHasKey('replay_gain_track', $dto);
        $this->assertArrayHasKey('replay_gain_album', $dto);
        $this->assertArrayHasKey('has_lyrics', $dto);
        $this->assertNull($dto['replay_gain_track']);
        $this->assertNull($dto['replay_gain_album']);
        $this->assertFalse($dto['has_lyrics']);
    }

    /** @return array<string, array{mixed, bool}> */
    public static function lyricsPresenceArms(): array
    {
        return [
            'stored text' => ['lyric text', true],
            'empty string is NOT lyrics' => ['', false],
            'null column' => [null, false],
        ];
    }

    #[Test]
    #[DataProvider('lyricsPresenceArms')]
    public function testHasLyricsFlagArms(mixed $stored, bool $expected): void
    {
        $dto = $this->getTrackDto($this->trackRow(['lyrics' => $stored]));

        $this->assertSame($expected, $dto['has_lyrics']);
    }

    /** @return array<string, array{mixed, float|null}> */
    public static function gainNarrowingArms(): array
    {
        return [
            'numeric string (emulated prepare)' => ['-8.42', -8.42],
            'padded numeric string' => [' 1.5 ', 1.5],
            'exponent form' => ['1e2', 100.0],
            'positive sign' => ['+3.25', 3.25],
            'native float' => [-8.42, -8.42],
            'native int' => [3, 3.0],
            // null-vs-0 law: 0.0 dB is a legitimate stored gain value, NOT
            // absence. Any falsy-collapse in toFloatOrNull (e.g. rejecting
            // values <= 0, or `?: null` on the result) drops real data here.
            'zero dB is data, not absence' => ['0.0', 0.0],
            // The scanner normalizes exotic tag spellings at extraction time
            // (part 1); a DOUBLE column can never carry them, so the boundary
            // reports them as "no gain data" instead of guessing.
            'suffixed dB string is a schema violation' => ['-8.42 dB', null],
            'decimal-comma string is a schema violation' => ['8,42', null],
            'N/A sentinel' => ['N/A', null],
            'infinite sentinel' => ['infinite', null],
            'empty string' => ['', null],
            'bool' => [true, null],
            'null column' => [null, null],
        ];
    }

    #[Test]
    #[DataProvider('gainNarrowingArms')]
    public function testGainNarrowingFamily(mixed $stored, ?float $expected): void
    {
        $dto = $this->getTrackDto($this->trackRow(['replay_gain_track' => $stored]));
        $actual = $dto['replay_gain_track'];

        // null-vs-0 law (S035b DTO): 0.0 dB is a legitimate stored gain, null
        // is "no gain data". assertEquals alone cannot pin this — PHPUnit
        // treats null == 0.0 loosely, so a falsy-collapse in toFloatOrNull
        // would turn zero data into null and still satisfy assertEquals. The
        // presence/absence CLASS must match exactly before the value check.
        $this->assertSame(
            $expected === null,
            $actual === null,
            'zero dB (0.0) and absence (null) are distinct wire states'
        );

        // assertEquals (not assertSame): a whole-valued float may round-trip
        // through json as int under this box's serialize_precision — clients
        // parse both as the same number. Fractional arms keep exact float
        // identity via testTrackDtoCarriesRawGainAndLyricsPresence.
        $this->assertEquals($expected, $actual);
    }

    #[Test]
    public function testGainIsPassedThroughUnclamped(): void
    {
        // Round-trip fidelity law (migration 139 semantics): absurd-but-valid
        // dB values are the CLIENT's business, not a server clamp target.
        $dto = $this->getTrackDto($this->trackRow([
            'replay_gain_track' => '-1234.5',
            'replay_gain_album' => '9876.5',
        ]));

        $this->assertSame(-1234.5, $dto['replay_gain_track']);
        $this->assertSame(9876.5, $dto['replay_gain_album']);
    }

    #[Test]
    public function testListTracksSurfaceCarriesTheKeys(): void
    {
        $this->musicLibrary->method('getAllTracks')->willReturn([
            $this->trackRow(['lyrics' => 'text', 'replay_gain_track' => '-9.00']),
        ]);
        $this->musicLibrary->method('getTracksCount')->willReturn(1);

        /** @var array{tracks: list<array<string, mixed>>} $body */
        $body = json_decode($this->controller->listTracks(new Request(), [])->body, true);

        $this->assertEquals(-9.0, $body['tracks'][0]['replay_gain_track']);
        $this->assertNull($body['tracks'][0]['replay_gain_album']);
        $this->assertTrue($body['tracks'][0]['has_lyrics']);
    }

    #[Test]
    public function testNowPlayingSurfaceCarriesTheKeys(): void
    {
        $request = new Request();
        $request->userId = 'user-123';

        $this->sessionManager->method('getUserSessions')->willReturn([
            [
                'id' => 'session-456',
                'user_id' => 'user-123',
                'current_media_id' => 'track-42',
                'position_ticks' => 1,
                'playback_state' => 'playing',
            ],
        ]);
        $this->musicLibrary->method('findTrackByMediaItemId')->willReturn(
            $this->trackRow(['replay_gain_album' => '2.00'])
        );

        /** @var array{now_playing: array{track: array<string, mixed>}} $body */
        $body = json_decode($this->controller->nowPlaying($request, [])->body, true);

        $this->assertEquals(2.0, $body['now_playing']['track']['replay_gain_album']);
        $this->assertNull($body['now_playing']['track']['replay_gain_track']);
        $this->assertFalse($body['now_playing']['track']['has_lyrics']);
    }

    #[Test]
    public function testAlbumEmbeddedTracksCarryTheKeys(): void
    {
        $this->musicLibrary->method('getAllAlbums')->willReturn([[
            'id' => 7,
            'artist_id' => 3,
            'media_item_id' => 'album-uuid',
            'title' => 'Real Album',
            'sort_title' => 'Real Album',
            'year' => 2020,
            'total_tracks' => 1,
            'total_discs' => 1,
            'album_art_url' => null,
            'artist_name' => 'Real Artist',
        ]]);
        $this->musicLibrary->method('getTracksByAlbumIds')->willReturn([
            7 => [$this->trackRow(['lyrics' => 'album-embedded lyric', 'replay_gain_track' => '-7.5'])],
        ]);
        $this->musicLibrary->method('getTrackCountsByAlbumIds')->willReturn([7 => 1]);
        $this->musicLibrary->method('getAlbumsCount')->willReturn(1);

        /** @var array{albums: list<array{tracks: list<array<string, mixed>>}>} $body */
        $body = json_decode($this->controller->listAlbums(new Request(), [])->body, true);

        $embedded = $body['albums'][0]['tracks'][0];
        $this->assertSame(-7.5, $embedded['replay_gain_track']);
        $this->assertTrue($embedded['has_lyrics']);
    }

    #[Test]
    public function testLyricsRouteServesStoredText(): void
    {
        $this->musicLibrary->method('findTrackByMediaItemId')->willReturn(
            $this->trackRow(['lyrics' => "[00:01.00]first line"])
        );

        $response = $this->controller->getTrackLyrics(new Request(), ['id' => 'track-42']);

        $this->assertSame(200, $response->statusCode);
        $this->assertSame(
            ['track_id' => 'track-42', 'lyrics' => '[00:01.00]first line'],
            json_decode($response->body, true)
        );
    }

    #[Test]
    public function testLyricsRouteAndHasLyricsNeverDisagreeOnEmptyStoredText(): void
    {
        $row = $this->trackRow(['lyrics' => '']);
        $this->musicLibrary->method('findTrackByMediaItemId')->willReturn($row);

        /** @var array{track: array<string, mixed>} $dtoBody */
        $dtoBody = json_decode($this->controller->getTrack(new Request(), ['id' => 'track-42'])->body, true);
        $lyricsResponse = $this->controller->getTrackLyrics(new Request(), ['id' => 'track-42']);

        $this->assertFalse($dtoBody['track']['has_lyrics']);
        $this->assertSame(200, $lyricsResponse->statusCode);
        /** @var array{track_id: string, lyrics: mixed} $lyricsBody */
        $lyricsBody = json_decode($lyricsResponse->body, true);
        $this->assertArrayHasKey('lyrics', $lyricsBody);
        $this->assertNull($lyricsBody['lyrics']);
    }

    #[Test]
    public function testLyricsRouteReturnsNullForNullColumn(): void
    {
        $this->musicLibrary->method('findTrackByMediaItemId')->willReturn(
            $this->trackRow(['lyrics' => null])
        );

        $response = $this->controller->getTrackLyrics(new Request(), ['id' => 'track-42']);

        $this->assertSame(
            ['track_id' => 'track-42', 'lyrics' => null],
            json_decode($response->body, true)
        );
    }

    #[Test]
    public function testLyricsRouteRequiresTrackId(): void
    {
        $this->musicLibrary->expects($this->never())->method('findTrackByMediaItemId');

        $response = $this->controller->getTrackLyrics(new Request(), []);

        $this->assertSame(400, $response->statusCode);
        $this->assertSame(['error' => 'Track ID is required'], json_decode($response->body, true));
    }

    #[Test]
    public function testLyricsRouteNotFoundEnvelopeIsByteIdentToGetTrack(): void
    {
        $this->musicLibrary->method('findTrackByMediaItemId')->willReturn(null);

        $lyrics = $this->controller->getTrackLyrics(new Request(), ['id' => 'nope']);
        $track = $this->controller->getTrack(new Request(), ['id' => 'nope']);

        $this->assertSame(404, $lyrics->statusCode);
        $this->assertSame($track->statusCode, $lyrics->statusCode);
        $this->assertSame($track->body, $lyrics->body);
    }
}
