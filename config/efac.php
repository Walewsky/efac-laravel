<?php

declare(strict_types=1);

return [
    'base_url' => env('EFAC_BASE_URL', 'https://api.g-efac.com'),

    'client_id' => env('EFAC_CLIENT_ID'),

    'secret' => env('EFAC_CLIENT_SECRET'),

    'scope' => env('EFAC_SCOPE', 'efac.v1'),

    // Cache store backing the access token. null uses the default store.
    'cache_store' => env('EFAC_CACHE_STORE'),

    'connect_timeout' => (int) env('EFAC_CONNECT_TIMEOUT', 5),

    'timeout' => (int) env('EFAC_TIMEOUT', 30),
];
