<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Playback;

use Phlix\Auth\UserRepository;
use Phlix\Media\Playback\GaplessPlaybackManager;
use Phlix\Media\Playback\PlaybackPreferences;
use PHPUnit\Framework\TestCase;

/**
 * S-server-stream-20: behavioral pins for the gapless preferences reader.
 *
 * The class had zero test coverage; every arm of getPreferences() is pinned
 * here to its OBSERVABLE behavior — the empty-user short-circuit (no cache
 * write, no repository read), the per-user cache hit, the JSON-string and
 * array storage shapes of the `playback_preferences` setting, and the
 * fallback-to-default arm that CACHES the default so a settings-less user
 * stops re-hitting the repository.
 */
final class GaplessPlaybackManagerTest extends TestCase
{
    public function test_empty_user_id_returns_defaults_without_touching_the_repository(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->never())->method('getSettings');

        $manager = new GaplessPlaybackManager($repo);
        $prefs = $manager->getPreferences('');

        $this->assertSame(0, $prefs->crossfadeDuration);
        $this->assertSame(0.3, $prefs->crossfadeFadeOut);
        $this->assertSame(0.3, $prefs->crossfadeFadeIn);
    }

    public function test_json_string_setting_is_decoded_into_preferences(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('getSettings')
            ->with('user-1')
            ->willReturn(['playback_preferences' => '{"crossfadeDuration":12,"crossfadeFadeOut":0.8}']);

        $prefs = (new GaplessPlaybackManager($repo))->getPreferences('user-1');

        // Fade-in key is absent → its clamp default (0.3) applies.
        $this->assertSame(12, $prefs->crossfadeDuration);
        $this->assertSame(0.8, $prefs->crossfadeFadeOut);
        $this->assertSame(0.3, $prefs->crossfadeFadeIn);
    }

    public function test_array_setting_is_used_directly(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('getSettings')->willReturn([
            'playback_preferences' => ['crossfadeDuration' => 5, 'crossfadeFadeOut' => 0.4, 'crossfadeFadeIn' => 0.6],
        ]);

        $prefs = (new GaplessPlaybackManager($repo))->getPreferences('user-1');

        $this->assertSame(5, $prefs->crossfadeDuration);
        $this->assertSame(0.4, $prefs->crossfadeFadeOut);
        $this->assertSame(0.6, $prefs->crossfadeFadeIn);
    }

    public function test_settings_are_read_once_then_served_from_the_cache(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('getSettings')
            ->with('user-1')
            ->willReturn(['playback_preferences' => ['crossfadeDuration' => 7]]);

        $manager = new GaplessPlaybackManager($repo);
        $first = $manager->getPreferences('user-1');
        $second = $manager->getPreferences('user-1');

        $this->assertSame($first, $second, 'the cache arm must hand back the same instance');
        $this->assertSame(7, $first->crossfadeDuration);
    }

    public function test_missing_preference_key_falls_back_to_the_cached_default(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())
            ->method('getSettings')
            ->with('user-2')
            ->willReturn(['theme' => 'midnight']);

        $manager = new GaplessPlaybackManager($repo);
        $prefs = $manager->getPreferences('user-2');

        $this->assertSame(0, $prefs->crossfadeDuration);
        $this->assertFalse($prefs->isCrossfadeEnabled());

        // The fallback is CACHED under the user id: a second read never
        // re-consults the repository (the once() above would not allow it).
        $this->assertSame($prefs, $manager->getPreferences('user-2'));
    }

    public function test_malformed_json_falls_back_to_the_default(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('getSettings')->willReturn(['playback_preferences' => '{not json']);

        $prefs = (new GaplessPlaybackManager($repo))->getPreferences('user-3');

        $this->assertEquals(PlaybackPreferences::fromRaw(null, null, null), $prefs);
    }

    public function test_null_settings_and_unwired_repository_both_default(): void
    {
        $repoNull = $this->createMock(UserRepository::class);
        $repoNull->method('getSettings')->willReturn(null);
        $this->assertSame(0, (new GaplessPlaybackManager($repoNull))->getPreferences('user-4')->crossfadeDuration);

        $this->assertSame(
            0.3,
            (new GaplessPlaybackManager(null))->getPreferences('user-5')->crossfadeFadeIn
        );
    }

    public function test_from_raw_clamps_out_of_range_and_non_numeric_values(): void
    {
        $this->assertSame(300, PlaybackPreferences::fromRaw(9999, null, null)->crossfadeDuration);
        $this->assertSame(0, PlaybackPreferences::fromRaw(-5, null, null)->crossfadeDuration);
        $this->assertSame(12, PlaybackPreferences::fromRaw('12', null, null)->crossfadeDuration);
        $this->assertSame(0, PlaybackPreferences::fromRaw('abc', null, null)->crossfadeDuration);
        $this->assertSame(1.0, PlaybackPreferences::fromRaw(null, 2.0, null)->crossfadeFadeOut);
        // r1 review cure: fromRaw's positional order is (duration, fade-OUT,
        // fade-IN); the -1 clamp arm must feed the THIRD parameter to assert
        // the fade-in floor, which is what the assertion names.
        $this->assertSame(0.0, PlaybackPreferences::fromRaw(null, null, -1)->crossfadeFadeIn);
        $this->assertSame(0.8, PlaybackPreferences::fromRaw(null, '0.8', null)->crossfadeFadeOut);

        $enabled = PlaybackPreferences::fromRaw(4, null, null);
        $this->assertTrue($enabled->isCrossfadeEnabled());
        $this->assertSame(
            ['crossfadeDuration' => 4, 'crossfadeFadeOut' => 0.3, 'crossfadeFadeIn' => 0.3],
            $enabled->toArray()
        );
    }
}
