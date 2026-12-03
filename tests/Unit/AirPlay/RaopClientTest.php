<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\AirPlay;

use PHPUnit\Framework\TestCase;
use Phlix\AirPlay\RaopClient;
use Phlix\Tests\Support\AirPlay\RaopWireRecorder;

class RaopClientTest extends TestCase
{
    public function test_build_announce_payload_contains_audio_format(): void
    {
        $client = new RaopClient('192.168.1.100', 7000);

        $payload = $client->buildAnnouncePayload(
            'http://example.com/stream.m3u8',
            'audio/mp4',
            3600
        );

        $this->assertStringContainsString('ANNOUNCE', $payload);
        $this->assertStringContainsString('192.168.1.100', $payload);
        $this->assertStringContainsString('mpeg4-generic', $payload);
    }

    public function test_flush_sends_rtsp_flush_command(): void
    {
        $client = new RaopClient('192.168.1.100', 7000);

        $result = $client->flush(0);

        $this->assertArrayHasKey('cseq', $result);
        $this->assertArrayHasKey('rtp_time', $result);
        $this->assertSame(0, $result['rtp_time']);
        $this->assertSame('flushed', $result['status']);
    }

    public function test_get_rtp_info_parses_response(): void
    {
        $client = new RaopClient('192.168.1.100', 7000);

        $result = $client->getRtpInfo();

        $this->assertArrayHasKey('cseq', $result);
        $this->assertArrayHasKey('latency_ms', $result);
        $this->assertArrayHasKey('device_host', $result);
        $this->assertSame('192.168.1.100', $result['device_host']);
    }

    public function test_get_latency_returns_default_value(): void
    {
        $client = new RaopClient('192.168.1.100', 7000);

        $latency = $client->getLatency();

        // Default AirPlay latency is around 220ms
        $this->assertSame(220, $latency);
    }

    public function test_build_announce_payload_includes_content_type(): void
    {
        $client = new RaopClient('192.168.1.100', 7000);

        $payloadAac = $client->buildAnnouncePayload(
            'http://example.com/stream.m3u8',
            'audio/aac',
            0
        );

        $payloadMp4 = $client->buildAnnouncePayload(
            'http://example.com/stream.m3u8',
            'audio/mp4',
            0
        );

        // Both should contain mpeg4-generic for AAC audio
        $this->assertStringContainsString('mpeg4-generic', $payloadAac);
        $this->assertStringContainsString('mpeg4-generic', $payloadMp4);
    }

    /**
     * Mock-first RAOP transport (S-server-devices-03): replaces the sendRaw()
     * socket seam with a recording double that replays a canned RTSP reply,
     * so ack logic is testable without dialing a live device.
     */
    private function transportDouble(RaopWireRecorder $recorder): RaopClient
    {
        return new class ($recorder) extends RaopClient {
            public function __construct(private RaopWireRecorder $recorder)
            {
                parent::__construct('127.0.0.1', 7000);
            }

            protected function sendRaw(string $data): string
            {
                $this->recorder->sent[] = $data;

                return $this->recorder->reply;
            }
        };
    }

    public function test_announce_claims_acked_only_on_rtsp_200(): void
    {
        $recorder = new RaopWireRecorder("RTSP/1.0 200 OK\r\nCSeq: 1\r\n\r\n");
        $client = $this->transportDouble($recorder);

        $result = $client->announce(
            "ANNOUNCE * RTSP/1.0\r\nContent-Type: application/sdp\r\n\r\nv=0\r\n"
        );

        $this->assertTrue($result['acked']);
        $this->assertSame(200, $result['status']);

        // The bytes that reached the "wire" must be a complete RTSP request.
        $request = $recorder->sent[0];
        $this->assertStringContainsString('ANNOUNCE * RTSP/1.0', $request);
        $this->assertStringContainsString('CSeq: 1', $request);
        $this->assertStringContainsString('Content-Length: 5', $request);
        $this->assertStringContainsString('v=0', $request);
    }

    public function test_announce_without_device_reply_is_not_acked(): void
    {
        $recorder = new RaopWireRecorder('');
        $client = $this->transportDouble($recorder);

        $result = $client->announce("ANNOUNCE * RTSP/1.0\r\n\r\nv=0\r\n");

        $this->assertFalse($result['acked']);
        $this->assertSame(0, $result['status']);
    }

    public function test_record_drives_real_rtsp_request_and_acks_200(): void
    {
        $recorder = new RaopWireRecorder("RTSP/1.0 200 OK\r\nCSeq: 1\r\n\r\n");
        $client = $this->transportDouble($recorder);

        $result = $client->record();

        $this->assertTrue($result['acked']);
        $this->assertSame(200, $result['status']);
        $this->assertStringStartsWith('RECORD * RTSP/1.0', $recorder->sent[0]);
    }

    public function test_record_error_reply_is_not_acked(): void
    {
        $recorder = new RaopWireRecorder("RTSP/1.0 500 Internal Server Error\r\nCSeq: 1\r\n\r\n");
        $client = $this->transportDouble($recorder);

        $result = $client->record();

        $this->assertFalse($result['acked']);
        $this->assertSame(500, $result['status']);
    }

    public function test_record_carries_the_active_session_header(): void
    {
        $recorder = new RaopWireRecorder("RTSP/1.0 200 OK\r\nCSeq: 2\r\n\r\n");
        $client = $this->transportDouble($recorder);
        $client->setSessionId('4242');

        $result = $client->record();

        $this->assertTrue($result['acked']);
        $this->assertStringContainsString('Session: 4242', $recorder->sent[0]);
    }

    public function test_teardown_drives_real_rtsp_request_and_acks_200(): void
    {
        $recorder = new RaopWireRecorder("RTSP/1.0 200 OK\r\nCSeq: 1\r\n\r\n");
        $client = $this->transportDouble($recorder);

        $result = $client->teardown();

        $this->assertTrue($result['acked']);
        $this->assertStringStartsWith('TEARDOWN * RTSP/1.0', $recorder->sent[0]);
    }

    public function test_teardown_error_reply_is_not_acked(): void
    {
        $recorder = new RaopWireRecorder("RTSP/1.0 453 Not Here\r\nCSeq: 1\r\n\r\n");
        $client = $this->transportDouble($recorder);

        $result = $client->teardown();

        $this->assertFalse($result['acked']);
        $this->assertSame(453, $result['status']);
    }
}
