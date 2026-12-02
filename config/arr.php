<?php

return [
    // Scheme enforcement (matches WorkermanArrTransport exactly): the transport
    // accepts only explicit http/https URLs. https:// always verifies the peer
    // certificate and pins the hostname; http:// is allowed to the literal
    // loopback hosts the transport recognizes (the name localhost, IPv4
    // 127.0.0.0/8 addresses, and ::1) and to
    // other hosts ONLY when this flag is the literal true. *arr API keys travel
    // in the query string, so enabling this puts the key on the wire in
    // plaintext — set it only for a trusted private network. Absent, non-true,
    // or an unreadable file all fail closed (verification stays strict).
    'allow_insecure' => false,
    'sonarr' => [
        'url' => 'http://localhost:8989',
        'api_key' => '',
        'enabled' => false,
    ],
    'radarr' => [
        'url' => 'http://localhost:7878',
        'api_key' => '',
        'enabled' => false,
    ],
    'bazarr' => [
        'url' => 'http://localhost:6767',
        'api_key' => '',
        'enabled' => false,
    ],
    'prowlarr' => [
        'url' => 'http://localhost:9696',
        'api_key' => '',
        'enabled' => false,
    ],
];
