<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Support\AirPlay;

/**
 * Mock-first RAOP transport sink (S-server-devices-03).
 *
 * Holds the canned RTSP reply a RaopClient double should answer with and
 * records every request the client tried to put on the wire, so ack-law
 * tests run with zero device I/O — never a live dial.
 */
final class RaopWireRecorder
{
    /** @var list<string> Requests handed to the wire seam, in order */
    public array $sent = [];

    public function __construct(public string $reply = '')
    {
    }
}
