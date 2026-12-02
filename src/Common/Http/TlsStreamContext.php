<?php

/**
 * Phlix media server component: Common HTTP.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Common\Http;

use RuntimeException;

/**
 * The single source of the VERIFIED stream-context array for every outbound
 * `workerman/http-client` connection made by this server.
 *
 * ## Why a factory must exist (phlix-server-platform-001)
 *
 * `workerman/http-client`'s `ConnectionPool::create()` (vendor
 * `workerman/http-client/src/ConnectionPool.php:221-227`) builds EVERY
 * connection from this context:
 *
 *     ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]
 *
 * — certificate verification OFF by default. A client that merely sets a
 * timeout and connects to an `https://` endpoint silently accepts any cert
 * from any machine in the path. Callers must supply a `context` option to
 * turn verification back on, and the merge at ConnectionPool.php:236-238 is
 * at the TOP level: an options `'context' => ['ssl' => …]` REPLACES the
 * vendor `ssl` sub-array wholesale (it does not extend it). This factory is
 * that wholesale replacement, and it is the ONLY place in the estate that
 * spells the verification options — a consumer that hand-rolls its own ssl
 * array re-opens the exact hole this class closes.
 *
 * Because the replacement drops the pool's dynamically-set `peer_name`, the
 * host to match is taken from the stream URI instead: `AsyncTcpConnection`
 * dials `ssl://host:port` with the hostname intact, and PHP's client-side
 * stream crypto defaults `peer_name` (and SNI) to the transport URI host, so
 * name verification is unchanged — it is simply implicit rather than passed
 * as an option.
 *
 * ## Operator trust anchor
 *
 * `PHLIX_CA_BUNDLE` overrides the trust store with a named CA bundle (for
 * private CAs on internal endpoints). Setting it only ADDS trust material —
 * verification flags stay on. A value that names an unreadable path throws:
 * an operator who thinks they pinned a CA and did not is the failure mode
 * worth failing loudly for.
 */
final class TlsStreamContext
{
    /**
     * The verified ssl context: peer verification on, name verification on,
     * SNI on, self-signed acceptance gone (the vendor default's
     * `allow_self_signed => true` is absent from this array, and replacing
     * the vendor `ssl` sub-array is what drops it).
     *
     * @return array{ssl: array<string, bool|string>}
     */
    public static function verified(): array
    {
        $ssl = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI' => true,
        ];

        $bundle = getenv('PHLIX_CA_BUNDLE');
        if (is_string($bundle) && $bundle !== '') {
            if (!is_readable($bundle)) {
                throw new RuntimeException(
                    'PHLIX_CA_BUNDLE names an unreadable CA bundle: ' . $bundle
                );
            }
            $ssl['cafile'] = $bundle;
            $ssl['capture_peer_cert'] = true;
        }

        return ['ssl' => $ssl];
    }
}
