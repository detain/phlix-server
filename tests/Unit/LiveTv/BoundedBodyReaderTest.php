<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv;

use Phlix\LiveTv\BoundedBodyReader;
use PHPUnit\Framework\TestCase;

/**
 * S-server-stream-20: pins for the response-body size guard shared by the
 * LiveTV outbound fetches (the COMSKIP EDL parser consumes it at
 * src/LiveTv/ComskipEdlParser.php:96; any peer that can answer with an
 * unbounded body must read through here).
 *
 * The contract is the +1 over-read: `read($handle, $maxBytes)` is allowed to
 * return AT MOST $maxBytes + 1 bytes, and the extra byte is the caller's
 * rejection signal — "there was more than you were willing to buffer" —
 * without ever actually buffering the surplus. The arms below pin both sides
 * of that boundary (cap-1, exact cap, cap+1, cap+500) plus the loud failure
 * on a dead handle (a false stream_get_contents must never masquerade as an
 * empty body, which would silently parse as "no markers").
 *
 * @see BoundedBodyReader
 */
final class BoundedBodyReaderTest extends TestCase
{
    /** @param resource $handle */
    private function writeAndRewind($handle, string $payload): void
    {
        $written = fwrite($handle, $payload);
        $this->assertNotFalse($written);
        rewind($handle);
    }

    public function test_a_body_under_the_cap_is_returned_whole(): void
    {
        $handle = fopen('php://temp', 'r+');
        $this->assertNotFalse($handle);
        $this->writeAndRewind($handle, 'short body');

        $this->assertSame('short body', BoundedBodyReader::read($handle, 4096));
        fclose($handle);
    }

    public function test_a_body_exactly_at_the_cap_reads_back_whole_with_no_over_read(): void
    {
        $handle = fopen('php://temp', 'r+');
        $this->assertNotFalse($handle);
        $payload = str_repeat('a', 100);
        $this->writeAndRewind($handle, $payload);

        $this->assertSame(100, strlen(BoundedBodyReader::read($handle, 100)));
        fclose($handle);
    }

    public function test_one_byte_over_the_cap_yields_the_rejection_signal(): void
    {
        $handle = fopen('php://temp', 'r+');
        $this->assertNotFalse($handle);
        $this->writeAndRewind($handle, str_repeat('b', 101));

        $read = BoundedBodyReader::read($handle, 100);
        $this->assertSame(101, strlen($read), 'cap+1 bytes returned means "the body was too long" to the caller.');
        fclose($handle);
    }

    public function test_a_runaway_body_is_still_bounded_to_cap_plus_one(): void
    {
        $handle = fopen('php://temp', 'r+');
        $this->assertNotFalse($handle);
        $this->writeAndRewind($handle, str_repeat('c', 600));

        $this->assertSame(101, strlen(BoundedBodyReader::read($handle, 100)));
        fclose($handle);
    }

    public function test_a_dead_handle_fails_loud_instead_of_reading_empty(): void
    {
        $handle = fopen('php://temp', 'r+');
        $this->assertNotFalse($handle);
        fclose($handle);

        // r1 review cure: on PHP 8 a CLOSED resource is rejected by
        // stream_get_contents() itself with a TypeError before the reader's
        // false-return arm can answer — the reader carries no is_resource()
        // guard, so the TypeError is the observable contract for this shape
        // (the RuntimeException stays the documented arm for a VALID stream
        // whose read fails, which no local handle shape can force).
        $this->expectException(\TypeError::class);
        /** @var resource $handle already closed — PHP 8 rejects it as invalid */
        BoundedBodyReader::read($handle, 4096);
    }
}
