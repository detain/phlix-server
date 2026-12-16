<?php

/**
 * Phlix media server test double: Media\Music.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Music;

use Phlix\Media\Music\MusicLibraryScanner;

/**
 * Test-local scanner double: mirrors ProbeCountingScanner's fixed tag map
 * plus the three S-once-35 keys, parameterizable so the predicate arms are
 * exercised without touching the shared (final) double.
 *
 * @internal
 */
final class LyricTagScanner extends MusicLibraryScanner
{
    public int $probeCount = 0;
    public ?string $lyrics = null;
    public ?float $replayGainTrack = null;
    public ?float $replayGainAlbum = null;

    public function resetProbes(): void
    {
        $this->probeCount = 0;
    }

    #[\Override]
    protected function readConcurrency(): int
    {
        return 1;
    }

    /**
     * The parent allows null (a failed read falls through); this double always
     * succeeds, so its honest signature narrows to a full map — covariant with
     * the protected contract, phpstan-clean (S-once-35 r1).
     *
     * @return array<string, mixed>
     */
    #[\Override]
    protected function probeViaGetId3(string $path): array
    {
        $this->probeCount++;

        return [
            'artist' => 'Tagged Artist',
            'album' => 'Tagged Album ' . basename(dirname($path)),
            'title' => basename($path, '.mp3'),
            'track_number' => 1,
            'disc_number' => 1,
            'duration_secs' => 123,
            'year' => 2026,
            'genre' => 'Rock',
            'lyrics' => $this->lyrics,
            'replay_gain_track' => $this->replayGainTrack,
            'replay_gain_album' => $this->replayGainAlbum,
        ];
    }

    /** @return array<string, mixed>|null */
    #[\Override]
    protected function probeViaFfprobe(string $path): ?array
    {
        throw new \LogicException('ffprobe path must not run in this test');
    }
}
