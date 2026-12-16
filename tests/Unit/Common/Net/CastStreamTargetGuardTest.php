<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Net;

use Phlix\Auth\SignedUrl;
use Phlix\Config\EffectiveConfig;
use Phlix\Common\Net\CastStreamTargetGuard;
use PHPUnit\Framework\TestCase;

/**
 * [S-devices-04] Device-008 law: cast push targets are server-minted stream
 * URLs ONLY, and a stored mint is re-freshed (never forged) on restore.
 *
 * The push gate proves both halves of [r1]: the cryptographic signature and
 * an OWN authority — a valid mint republished under a foreign host is refused
 * (the signature covers path+exp+pid, never the host), while the configured
 * advertise host, the request's own Host header and loopback admit minted
 * bytes, and the auth-less /dlna/stream family is proven by those same own
 * authorities. The restore seam re-mints authentic expired URLs byte-for-byte
 * on the same path (and carries the profile binding), while foreign URLs and
 * forgeries pass through UNTOUCHED — the guard never signs an attacker's
 * string.
 */
final class CastStreamTargetGuardTest extends TestCase
{
    private const HOST = 'http://192.0.2.5:8096';

    /**
     * One fresh minted path per signed family — every [r1] authority leg
     * (request-Host accept, foreign-host refusal) loops the same population.
     */
    private const SIGNED_PATHS = [
        '/hls/job-9/master.m3u8',
        '/dash/job-9/manifest.mpd',
        '/livetv/timeshift/sess-1/stream',
        '/livetv/recording/44/stream',
        '/api/v1/audiobooks/7/stream',
        '/api/v1/media/9/stream',
    ];

    private string $configDir = '';

    #[\Override]
    protected function tearDown(): void
    {
        EffectiveConfig::reset();
        if ($this->configDir !== '') {
            @unlink($this->configDir . '/dlna.php');
            @rmdir($this->configDir);
            @rmdir(dirname($this->configDir));
            $this->configDir = '';
        }
        parent::tearDown();
    }

    /**
     * Pin the advertised authority for the auth-less /dlna/stream family.
     */
    private function bootAdvertiseHost(string $host): void
    {
        $this->configDir = sys_get_temp_dir() . '/phlix_dev04_' . uniqid('', true) . '/config';
        mkdir($this->configDir, 0o775, true);
        file_put_contents(
            $this->configDir . '/dlna.php',
            '<?php return ' . var_export(['advertise_host' => $host], true) . ";\n"
        );

        EffectiveConfig::bootstrap(null, null, $this->configDir);
    }

    private function mint(string $path, ?int $ttl = null, ?int $now = null, ?string $profileId = null): string
    {
        return self::HOST . SignedUrl::fromEnv()->mint($path, $ttl, $now, $profileId);
    }

    public function test_a_bare_foreign_url_is_not_pushable(): void
    {
        $this->assertFalse(CastStreamTargetGuard::isPushableStreamUrl('http://evil.example/x'));
    }

    public function test_a_known_path_on_a_foreign_host_without_signature_is_not_pushable(): void
    {
        $this->assertFalse(CastStreamTargetGuard::isPushableStreamUrl('http://evil.example/hls/job-9/master.m3u8'));
    }

    public function test_non_http_and_smuggled_shapes_are_not_pushable(): void
    {
        $userinfo = 'http://user:pw@evil.example/hls/job/master.m3u8';

        $this->assertFalse(CastStreamTargetGuard::isPushableStreamUrl('file:///etc/passwd'));
        $this->assertFalse(CastStreamTargetGuard::isPushableStreamUrl($userinfo));
        $this->assertFalse(CastStreamTargetGuard::isPushableStreamUrl("http://evil.example/hls/job/x\r\nX: 1"));
    }

    public function test_a_fresh_signature_makes_the_target_pushable_on_the_request_host_authority(): void
    {
        // [r1] The mint arrived on the same authority it names — the Host
        // header the push was dispatched with is that authority.
        foreach (self::SIGNED_PATHS as $path) {
            $this->assertTrue(CastStreamTargetGuard::isPushableStreamUrl($this->mint($path), '192.0.2.5:8096'), $path);
        }
    }

    public function test_a_fresh_signature_makes_the_target_pushable_on_the_advertised_host(): void
    {
        $this->bootAdvertiseHost('192.0.2.5:8096');

        $this->assertTrue(CastStreamTargetGuard::isPushableStreamUrl($this->mint('/hls/job-9/master.m3u8')));
        $this->assertTrue(CastStreamTargetGuard::isPushableStreamUrl($this->mint('/api/v1/media/9/stream')));
    }

    public function test_a_fresh_signature_makes_the_target_pushable_on_loopback(): void
    {
        $signer = SignedUrl::fromEnv();

        $this->assertTrue(CastStreamTargetGuard::isPushableStreamUrl(
            'http://127.0.0.1:8096' . $signer->mint('/hls/job-9/master.m3u8')
        ));
        $this->assertTrue(CastStreamTargetGuard::isPushableStreamUrl(
            'http://localhost:8096' . $signer->mint('/dash/job-9/manifest.mpd')
        ));
    }

    public function test_a_fresh_signature_under_a_foreign_authority_is_not_pushable(): void
    {
        // [r1] CONVICTION: the bytes ARE a fresh key-valid mint on a stream
        // path, but the signature covers path+exp+pid only — a foreign host
        // republishing them must never point a renderer at another server.
        $signer = SignedUrl::fromEnv();

        foreach (self::SIGNED_PATHS as $path) {
            $this->assertFalse(
                CastStreamTargetGuard::isPushableStreamUrl('http://evil.example' . $signer->mint($path)),
                $path
            );
        }

        // Even under an own request authority, a URL NAMING a foreign host
        // is refused — the header cannot launder someone else's hostname.
        $this->assertFalse(CastStreamTargetGuard::isPushableStreamUrl(
            'http://evil.example' . $signer->mint('/hls/job-9/master.m3u8'),
            '192.0.2.5:8096'
        ));
    }

    public function test_an_expired_signature_is_not_pushable(): void
    {
        $stale = $this->mint('/hls/job-9/master.m3u8', 1, time() - 60);

        $this->assertFalse(CastStreamTargetGuard::isPushableStreamUrl($stale));
    }

    public function test_a_forged_signature_is_not_pushable(): void
    {
        $url = $this->mint('/hls/job-9/master.m3u8');
        $forged = (string) preg_replace('/sig=[A-Za-z0-9_-]/', 'sig=X', $url, 1);

        $this->assertNotSame($url, $forged);
        $this->assertFalse(CastStreamTargetGuard::isPushableStreamUrl($forged));
    }

    public function test_a_profile_bound_mint_pushes_with_its_binding(): void
    {
        $url = $this->mint('/hls/job-9/master.m3u8', null, null, 'prof-1');

        $this->assertStringContainsString('pid=prof-1', $url);
        $this->assertTrue(CastStreamTargetGuard::isPushableStreamUrl($url, '192.0.2.5:8096'));
    }

    public function test_the_authless_dlna_family_requires_the_own_advertised_host(): void
    {
        $this->bootAdvertiseHost('192.0.2.10:8096');

        $this->assertTrue(CastStreamTargetGuard::isPushableStreamUrl('http://192.0.2.10:8096/dlna/stream/item-9'));
        $this->assertTrue(CastStreamTargetGuard::isPushableStreamUrl('http://192.0.2.10/dlna/stream/item-9'));
        $this->assertFalse(CastStreamTargetGuard::isPushableStreamUrl('http://evil.example/dlna/stream/item-9'));
    }

    public function test_the_authless_dlna_family_admits_loopback(): void
    {
        $this->bootAdvertiseHost('192.0.2.10:8096');

        $this->assertTrue(CastStreamTargetGuard::isPushableStreamUrl('http://127.0.0.1:8096/dlna/stream/item-9'));
        $this->assertTrue(CastStreamTargetGuard::isPushableStreamUrl('http://localhost:8096/dlna/stream/item-9'));
    }

    public function test_the_authless_dlna_family_admits_the_request_host_authority(): void
    {
        $this->bootAdvertiseHost('192.0.2.10:8096');

        $this->assertTrue(CastStreamTargetGuard::isPushableStreamUrl(
            'http://phlix.example:8443/dlna/stream/item-9',
            'phlix.example:8443'
        ));
    }

    public function test_empty_and_well_formed_didl_metadata_are_acceptable(): void
    {
        $this->assertTrue(CastStreamTargetGuard::isAcceptableMetadata(''));

        $didl = '<DIDL-Lite xmlns="urn:schemas-upnp-org:metadata-1-0/DIDL-Lite/">'
            . '<item id="9" parentID="-1" restricted="1"><title>Movie</title></item></DIDL-Lite>';
        $this->assertTrue(CastStreamTargetGuard::isAcceptableMetadata($didl));
    }

    public function test_markup_injection_metadata_is_rejected(): void
    {
        $this->assertFalse(CastStreamTargetGuard::isAcceptableMetadata(
            '<!DOCTYPE x [<!ENTITY y SYSTEM "file:///etc/passwd">]><DIDL-Lite>&y;</DIDL-Lite>'
        ));
        $this->assertFalse(CastStreamTargetGuard::isAcceptableMetadata('<DIDL>test</DIDL>'));
        $this->assertFalse(CastStreamTargetGuard::isAcceptableMetadata('<DIDL-Lite><broken'));
    }

    public function test_oversized_and_control_char_metadata_are_rejected(): void
    {
        $this->assertFalse(CastStreamTargetGuard::isAcceptableMetadata(str_repeat('<DIDL-Lite/>', 2000)));
        $this->assertFalse(CastStreamTargetGuard::isAcceptableMetadata("<DIDL-Lite>\n<item/></DIDL-Lite>"));
    }

    public function test_refresh_re_mints_an_authentic_expired_url(): void
    {
        $signer = SignedUrl::fromEnv();
        $stale = self::HOST . $signer->mint('/hls/job-9/master.m3u8', 1, time() - 60);

        $fresh = CastStreamTargetGuard::refreshStoredUrl($stale);

        $this->assertStringStartsWith(self::HOST . '/hls/job-9/master.m3u8?', $fresh);
        $this->assertNotSame($stale, $fresh);
        $this->assertMatchesRegularExpression('/[?&]exp=(\d+)/', $fresh);
        \preg_match('/[?&]exp=(\d+)/', $fresh, $expMatch);
        \preg_match('/[?&]sig=([A-Za-z0-9_-]+)/', $fresh, $sigMatch);
        $this->assertGreaterThan(time(), (int) $expMatch[1]);
        $this->assertTrue($signer->verify('/hls/job-9/master.m3u8', $expMatch[1], $sigMatch[1]));
    }

    public function test_refresh_keeps_the_profile_binding(): void
    {
        $signer = SignedUrl::fromEnv();
        $stale = self::HOST . $signer->mint('/hls/job-9/master.m3u8', 1, time() - 60, 'prof-1');

        $fresh = CastStreamTargetGuard::refreshStoredUrl($stale);

        \preg_match('/[?&]exp=(\d+)/', $fresh, $expMatch);
        \preg_match('/[?&]sig=([A-Za-z0-9_-]+)/', $fresh, $sigMatch);
        $this->assertStringContainsString('pid=prof-1', $fresh);
        $this->assertNotEmpty($expMatch);
        $this->assertNotEmpty($sigMatch);
        $this->assertTrue($signer->verify('/hls/job-9/master.m3u8', $expMatch[1], $sigMatch[1], null, 'prof-1'));
    }

    public function test_refresh_preserves_foreign_query_bytes(): void
    {
        $signer = SignedUrl::fromEnv();
        $stale = self::HOST . $signer->mint('/api/v1/artwork/9?size=large', 1, time() - 60);

        $fresh = CastStreamTargetGuard::refreshStoredUrl($stale);

        $this->assertStringContainsString('/api/v1/artwork/9?size=large&', $fresh);
        $this->assertNotSame($stale, $fresh);
    }

    public function test_refresh_leaves_current_and_foreign_and_forged_urls_untouched(): void
    {
        $freshMint = self::HOST . SignedUrl::fromEnv()->mint('/hls/job-9/master.m3u8');
        $forged = (string) preg_replace('/sig=[A-Za-z0-9_-]/', 'sig=X', $freshMint, 1);

        $this->assertSame($freshMint, CastStreamTargetGuard::refreshStoredUrl($freshMint));
        $this->assertSame($forged, CastStreamTargetGuard::refreshStoredUrl($forged));
        $external = 'http://example.com/audio.m3u8';
        $this->assertSame($external, CastStreamTargetGuard::refreshStoredUrl($external));
        $this->assertSame('/dlna/stream/9', CastStreamTargetGuard::refreshStoredUrl('/dlna/stream/9'));
    }

    public function test_refresh_re_mints_a_relative_expired_mint(): void
    {
        $signer = SignedUrl::fromEnv();
        $stale = $signer->mint('/hls/job-9/master.m3u8', 1, time() - 60);

        $fresh = CastStreamTargetGuard::refreshStoredUrl($stale);

        $this->assertStringStartsWith('/hls/job-9/master.m3u8?', $fresh);
        $this->assertNotSame($stale, $fresh);
    }

    public function test_refresh_never_signs_a_foreign_authority(): void
    {
        $signer = SignedUrl::fromEnv();
        $foreignMint = 'http://evil.example' . $signer->mint('/hls/job-9/master.m3u8', 1, time() - 60);

        $result = CastStreamTargetGuard::refreshStoredUrl($foreignMint);

        // The bytes ARE an authentic mint on the path (same key), so the seam
        // refreshes them onto the same prefix — what must NEVER happen is a
        // signature over a path the attacker chose freely.
        $this->assertStringStartsWith('http://evil.example/hls/job-9/master.m3u8?', $result);

        $this->assertSame(
            'http://evil.example/media/9.m3u8?exp=9999999999&sig=whatever',
            CastStreamTargetGuard::refreshStoredUrl('http://evil.example/media/9.m3u8?exp=9999999999&sig=whatever')
        );
    }
}
