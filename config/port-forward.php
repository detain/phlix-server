<?php

declare(strict_types=1);

use Phlix\Common\Env\EnvConfig;

/*
 * WARNING (exposure): with `auto` and `upnp_enabled` true (the defaults), the
 * server asks the LAN router via NAT-PMP/UPnP to publish `port` to the
 * internet. To opt out set PHLIX_PORT_FORWARD_AUTO=false and
 * PHLIX_UPNP_ENABLED=false, and delete any existing mapping on the router.
 * The defaults are owner-gated and intentionally unchanged here.
 *
 * Reads go through EnvConfig (getenv-first), so a plain process environment
 * (systemd `Environment=`, docker `ENV`) arms/disables these regardless of
 * PHP's variables_order, and the false words above (`0/false/no/off`,
 * case-insensitive) answer OFF instead of being cast to true.
 */
return [
    'port_forwarding' => [
        'auto' => EnvConfig::boolOptOut('PHLIX_PORT_FORWARD_AUTO'),
        'port' => EnvConfig::integer('PHLIX_EXTERNAL_PORT', 32400),
        'external_http_port' => EnvConfig::integer('PHLIX_EXTERNAL_HTTP_PORT', 8080),
        'external_https_port' => EnvConfig::integer('PHLIX_EXTERNAL_HTTPS_PORT', 8443),
        'stun_server' => EnvConfig::text('PHLIX_STUN_SERVER', 'stun.l.google.com'),
        'stun_port' => EnvConfig::integer('PHLIX_STUN_PORT', 19302),
        'upnp_enabled' => EnvConfig::boolOptOut('PHLIX_UPNP_ENABLED'),
    ],
];
