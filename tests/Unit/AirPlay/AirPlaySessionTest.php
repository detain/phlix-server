<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\AirPlay;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\AirPlay\AirPlayDevice;
use Phlix\AirPlay\AirPlaySession;
use Phlix\AirPlay\RaopClient;
use Phlix\Auth\SignedUrl;

/**
 * Device-002 law: STATE_STREAMING is claimed ONLY on device acks.
 *
 * Every fixture here is a mock-first transport double (no sockets): the
 * ACKING double proves the honest success path still reaches streaming,
 * the silent double proves a byte-less exchange can never mint the
 * 'streaming' label, and the re-attach pins prove restore without
 * re-verification never claims a live stream.
 */
class AirPlaySessionTest extends TestCase
{
    private function device(): AirPlayDevice
    {
        return new AirPlayDevice(
            deviceId: 'device-123',
            name: 'Test Device',
            host: '192.168.1.100',
            port: 7000,
            raopPort: 7000,
        );
    }

    /**
     * Transport double whose ANNOUNCE/RECORD/TEARDOWN are acked with RTSP 200.
     */
    private function ackingClient(): MockObject&RaopClient
    {
        $client = $this->createMock(RaopClient::class);
        $client->method('buildAnnouncePayload')
            ->willReturn('ANNOUNCE payload');
        $client->method('announce')
            ->willReturn(['acked' => true, 'status' => 200]);
        $client->method('record')
            ->willReturn(['acked' => true, 'status' => 200]);
        $client->method('teardown')
            ->willReturn(['acked' => true, 'status' => 200]);
        $client->method('flush')
            ->willReturn(['cseq' => 1, 'rtp_time' => 0, 'status' => 'flushed']);
        $client->method('getLatency')
            ->willReturn(220);

        return $client;
    }

    /**
     * Transport double that never acks (no status line arrives — the dead-device
     * shape: sendRaw returns '', parseRtspStatus reports 0).
     */
    private function silentClient(): MockObject&RaopClient
    {
        $client = $this->createMock(RaopClient::class);
        $client->method('buildAnnouncePayload')
            ->willReturn('ANNOUNCE payload');
        $client->method('announce')
            ->willReturn(['acked' => false, 'status' => 0]);
        $client->method('record')
            ->willReturn(['acked' => false, 'status' => 0]);
        $client->method('teardown')
            ->willReturn(['acked' => false, 'status' => 0]);
        $client->method('flush')
            ->willReturn(['cseq' => 0, 'rtp_time' => 0, 'status' => 'flushed']);
        $client->method('getLatency')
            ->willReturn(220);

        return $client;
    }

    public function test_start_stream_transitions_to_streaming(): void
    {
        $session = new AirPlaySession('session-456', $this->device(), $this->ackingClient());

        $result = $session->startStream('http://example.com/audio.m3u8', 'audio/mp4', 180);

        $this->assertSame('streaming', $result['status']);
        $this->assertSame('session-456', $result['session_id']);
        $this->assertSame('device-123', $result['device_id']);
        $this->assertSame(AirPlaySession::STATE_STREAMING, $session->getState());
    }

    /**
     * Acceptance pin (a): without a transport double that acks, startStream
     * never yields STATE_STREAMING — and a refused ANNOUNCE must not even
     * spend a RECORD attempt.
     */
    public function test_start_stream_without_transport_ack_never_claims_streaming(): void
    {
        $client = $this->silentClient();
        $client->expects($this->never())->method('record');

        $session = new AirPlaySession('session-456', $this->device(), $client);

        $result = $session->startStream('http://example.com/audio.m3u8', 'audio/mp4', 180);

        $this->assertSame('unsupported', $result['status']);
        $this->assertSame('raop_announce_not_acked', $result['reason']);
        $this->assertNotSame(AirPlaySession::STATE_STREAMING, $session->getState());
        $this->assertSame(AirPlaySession::STATE_IDLE, $session->getState());
    }

    public function test_start_stream_refused_when_record_not_acked(): void
    {
        $client = $this->createMock(RaopClient::class);
        $client->method('buildAnnouncePayload')->willReturn('ANNOUNCE payload');
        $client->method('announce')->willReturn(['acked' => true, 'status' => 200]);
        $client->method('record')->willReturn(['acked' => false, 'status' => 501]);

        $session = new AirPlaySession('session-456', $this->device(), $client);

        $result = $session->startStream('http://example.com/audio.m3u8', 'audio/mp4', 180);

        $this->assertSame('unsupported', $result['status']);
        $this->assertSame('raop_record_not_acked', $result['reason']);
        $this->assertSame(AirPlaySession::STATE_IDLE, $session->getState());
    }

    public function test_pause_transitions_to_paused(): void
    {
        $session = new AirPlaySession('session-456', $this->device(), $this->ackingClient());

        $session->startStream('http://example.com/audio.m3u8', 'audio/mp4', 180);

        $result = $session->pause();

        $this->assertSame('paused', $result['status']);
        $this->assertSame(AirPlaySession::STATE_PAUSED, $session->getState());
    }

    public function test_resume_transitions_to_streaming(): void
    {
        $session = new AirPlaySession('session-456', $this->device(), $this->ackingClient());

        $session->startStream('http://example.com/audio.m3u8', 'audio/mp4', 180);
        $session->pause();

        $result = $session->resume();

        $this->assertSame('streaming', $result['status']);
        $this->assertSame(AirPlaySession::STATE_STREAMING, $session->getState());
    }

    /**
     * The resume path answers to the same ack law as the start path: an
     * un-acked RECORD must not flip a paused session to streaming (the
     * Device-002 lie, second edition).
     */
    public function test_resume_without_record_ack_does_not_claim_streaming(): void
    {
        $client = $this->createMock(RaopClient::class);
        $client->method('buildAnnouncePayload')->willReturn('ANNOUNCE payload');
        $client->method('announce')->willReturn(['acked' => true, 'status' => 200]);
        $client->method('record')
            ->willReturn(['acked' => true, 'status' => 200], ['acked' => false, 'status' => 0]);
        $client->method('flush')
            ->willReturn(['cseq' => 1, 'rtp_time' => 0, 'status' => 'flushed']);

        $session = new AirPlaySession('session-456', $this->device(), $client);

        $session->startStream('http://example.com/audio.m3u8', 'audio/mp4', 180);
        $session->pause();

        $result = $session->resume();

        $this->assertSame('unsupported', $result['status']);
        $this->assertSame('raop_record_not_acked', $result['reason']);
        $this->assertNotSame(AirPlaySession::STATE_STREAMING, $session->getState());
        $this->assertSame(AirPlaySession::STATE_PAUSED, $session->getState());
    }

    public function test_stop_transitions_to_idle(): void
    {
        $session = new AirPlaySession('session-456', $this->device(), $this->ackingClient());

        $session->startStream('http://example.com/audio.m3u8', 'audio/mp4', 180);

        $result = $session->stop();

        $this->assertSame('stopped', $result['status']);
        $this->assertSame(AirPlaySession::STATE_IDLE, $session->getState());
        $this->assertTrue(
            $result['teardown_response']['acked'],
            'a session that claimed streaming must drive a real TEARDOWN',
        );
    }

    /**
     * A refused start leaves nothing on the device; stop() then answers an
     * honest local teardown (skipped, acked=false) instead of staging a
     * byte-less TEARDOWN ceremony.
     */
    public function test_stop_when_never_live_skips_wire_teardown(): void
    {
        $client = $this->silentClient();
        $client->expects($this->never())->method('teardown');

        $session = new AirPlaySession('session-456', $this->device(), $client);

        $session->startStream('http://example.com/audio.m3u8', 'audio/mp4', 180);

        $result = $session->stop();

        $this->assertSame('stopped', $result['status']);
        $this->assertSame(AirPlaySession::STATE_IDLE, $session->getState());
        $this->assertArrayHasKey('skipped', $result['teardown_response']);
        $this->assertFalse($result['teardown_response']['acked']);
    }

    /**
     * Acceptance pin (b): re-attach without re-verification does not claim
     * streaming. The media context is restored (control surface rebuilt),
     * but no acked exchange happened, so the state must not be promoted.
     */
    public function test_restore_stream_context_does_not_claim_streaming(): void
    {
        $client = $this->ackingClient();
        $client->expects($this->never())->method('announce');
        $client->expects($this->never())->method('record');
        $client->expects($this->never())->method('teardown');

        $session = new AirPlaySession('session-456', $this->device(), $client);

        $session->restoreStreamContext('http://example.com/audio.m3u8', 'audio/mp4');

        $this->assertSame('http://example.com/audio.m3u8', $session->getMediaUrl());
        $this->assertSame('audio/mp4', $session->getContentType());
        $this->assertNotSame(AirPlaySession::STATE_STREAMING, $session->getState());
        $this->assertSame(AirPlaySession::STATE_IDLE, $session->getState());
    }

    /**
     * The re-verification arm that exists TODAY: resume() sends a real,
     * acked RECORD, and only that promotes a re-attached session to streaming.
     */
    public function test_reattach_then_acked_resume_promotes_to_streaming(): void
    {
        $session = new AirPlaySession('session-456', $this->device(), $this->ackingClient());

        $session->restoreStreamContext('http://example.com/audio.m3u8', 'audio/mp4');

        $result = $session->resume();

        $this->assertSame('streaming', $result['status']);
        $this->assertSame(AirPlaySession::STATE_STREAMING, $session->getState());
    }

    /**
     * [S-devices-04] A restore replays the ORIGINAL minted URL today: a session
     * re-attached after the TTL dies on an expired signature. The restore seam
     * re-mints server-signed stream URLs (same path, same key, fresh expiry)
     * while foreign URLs pass through verbatim — the example.com pin above
     * stays exact, and control-plane states are untouched either way.
     */
    public function test_restore_stream_context_re_mints_an_expired_server_url(): void
    {
        $signer = SignedUrl::fromEnv();
        $expired = $signer->mint('/hls/job-9/master.m3u8', 1, time() - 60);
        $stale = 'http://192.0.2.5:8096' . $expired;

        $session = new AirPlaySession('session-456', $this->device(), $this->createMock(RaopClient::class));

        $session->restoreStreamContext($stale, 'audio/mp4');

        $fresh = $session->getMediaUrl();
        $this->assertIsString($fresh);
        $this->assertStringStartsWith('http://192.0.2.5:8096/hls/job-9/master.m3u8?', $fresh);
        $this->assertNotSame($stale, $fresh);

        \preg_match('/[?&]exp=(\d+)/', $fresh, $expMatch);
        \preg_match('/[?&]sig=([A-Za-z0-9_-]+)/', $fresh, $sigMatch);
        $this->assertNotEmpty($expMatch);
        $this->assertNotEmpty($sigMatch);
        $this->assertGreaterThan(\time(), (int) $expMatch[1]);
        $this->assertTrue($signer->verify('/hls/job-9/master.m3u8', $expMatch[1], $sigMatch[1]));
    }

    public function test_get_device_returns_device(): void
    {
        $device = $this->device();
        $session = new AirPlaySession('session-456', $device, $this->createMock(RaopClient::class));

        $this->assertSame($device, $session->getDevice());
        $this->assertSame('session-456', $session->getSessionId());
    }

    public function test_get_media_url_returns_null_initially(): void
    {
        $session = new AirPlaySession('session-456', $this->device(), $this->createMock(RaopClient::class));

        $this->assertNull($session->getMediaUrl());
    }

    public function test_get_content_type_returns_default(): void
    {
        $session = new AirPlaySession('session-456', $this->device(), $this->createMock(RaopClient::class));

        $this->assertSame('audio/mp4', $session->getContentType());
    }
}
