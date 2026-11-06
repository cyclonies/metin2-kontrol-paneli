<?php
/*
 * Kontrol Merkezi — Metin2 Sunucu Paneli
 */
return [

    // Never expose real error messages to the browser in production.
    'debug' => false,

    'timezone' => 'Europe/Istanbul',

    // Database, keys, sessions and temp files. Must NOT be reachable from the web.
    'storage_path' => dirname(__DIR__) . '/storage',

    // Public URL of the panel without a trailing slash, e.g. https://panel.example.com
    // null = detected from the request. Set it explicitly when the panel runs behind a proxy;
    // the Google sign-in redirect address is built from it.
    'base_url' => null,

    // Only trust X-Forwarded-For / X-Forwarded-Proto when the panel sits behind your own proxy.
    'trust_proxy' => false,
    'trust_proxy_header' => null, // e.g. 'CF-Connecting-IP' or 'X-Forwarded-For'
    // Which source addresses are actually your proxy. Proxy headers are read ONLY from these;
    // otherwise anyone could spoof X-Forwarded-For and bypass the IP allowlist and login throttle.
    // Empty list = loopback and private ranges only. Behind Cloudflare, add their ranges here
    // (https://www.cloudflare.com/ips/), e.g. '173.245.48.0/20', '103.21.244.0/22', …
    'trust_proxy_ips' => [],

    'session' => [
        'name' => 'M2SID',
        // Hard limit for a login, regardless of activity (seconds).
        'absolute_lifetime' => 12 * 3600,
    ],

    'ssh' => [
        'connect_timeout' => 12,   // seconds
        'exec_timeout' => 60,      // default for commands that wait for output
    ],

    'files' => [
        'editor_max_bytes' => 2 * 1024 * 1024,  // larger files can be downloaded, not edited
        'upload_chunk_bytes' => 4 * 1024 * 1024,
    ],

    // Live terminal (pure PHP, no daemon). One streaming request holds the SSH shell; after this
    // many seconds the browser reconnects transparently (with tmux on the server nothing is lost).
    'terminal' => [
        'max_seconds' => 1800,
        'max_concurrent' => 3,
    ],

    // Self-update (Settings → Güncellemeler). Packages are only ever fetched from these hosts,
    // and are rejected unless their SHA-256 matches the checksum published with the release.
    'updates' => [
        'allowed_hosts' => [
            'github.com',
            'api.github.com',
            'codeload.github.com',
            'objects.githubusercontent.com',
            'release-assets.githubusercontent.com',
            'raw.githubusercontent.com',
        ],
        // true = apply a package even when no checksum is published. Leave false: it removes the
        // only guarantee that the code you install is the code the release author built.
        'allow_unverified' => false,
    ],

    // Central catalog (packages, security tools, build dependency maps). The panel works without
    // it (built-in copy); the address can also be changed in Settings → Katalog.
    'catalog' => [
        'url' => '',
    ],
];
