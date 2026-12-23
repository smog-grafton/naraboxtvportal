<?php

return [
    // Read gateway only. Storage disks and stored origin URLs stay unchanged.
    'contabo_public_proxy' => [
        'enabled' => env('CONTABO_PUBLIC_PROXY_ENABLED', true),
        'origin_host' => env('CONTABO_ORIGIN_HOST', 'usc1.contabostorage.com'),
        'public_base_url' => env('CONTABO_PUBLIC_BASE_URL', 'https://con-nbx.naraboxtv.com'),
    ],
];
