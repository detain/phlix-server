<?php

declare(strict_types=1);

use Phlix\Common\Env\EnvConfig;

/*
 * DEFAULT-DENY posture (owner ruling on phlix-server-devices-022,
 * S-server-devices-23): `auto` and `upnp_enabled` ship FALSE. A fresh install
 * never asks the LAN router to publish `port` to the internet; exposure is an
 * explicit opt-in — set PHLIX_PORT_FORWARD_AUTO=true (plus PHLIX_UPNP_ENABLED=true
 * for the UPnP IGD leg; NAT-PMP alone does not need it), or flip the matching
 * `port-forward.*` admin settings, then restart. Turning the knobs off after a
 * mapping exists does NOT retract it — remove the mapping on the router (or run
 * `php scripts/port-forward.php disable` while still enabled) first.
 *
 * Reads go through EnvConfig (getenv-first), so a plain process environment
 * (systemd `Environment=`, docker `ENV`) arms/disables these regardless of
 * PHP's variables_order, and the bool word grammar (`1/true/yes/on` vs
 * `0/false/no/off`, case-insensitive) answers each way; unset/empty takes the
 * shipped default, which is now OFF.
 */
return [
    'port_forwarding' => [
        'auto' => EnvConfig::bool('PHLIX_PORT_FORWARD_AUTO'),
        'port' => EnvConfig::integer('PHLIX_EXTERNAL_PORT', 32400),
        'external_http_port' => EnvConfig::integer('PHLIX_EXTERNAL_HTTP_PORT', 8080),
        'external_https_port' => EnvConfig::integer('PHLIX_EXTERNAL_HTTPS_PORT', 8443),
        'stun_server' => EnvConfig::text('PHLIX_STUN_SERVER', 'stun.l.google.com'),
        'stun_port' => EnvConfig::integer('PHLIX_STUN_PORT', 19302),
        'upnp_enabled' => EnvConfig::bool('PHLIX_UPNP_ENABLED'),
    ],
];
