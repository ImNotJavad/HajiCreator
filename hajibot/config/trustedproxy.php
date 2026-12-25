<?php

$raw = trim((string) env('TRUSTED_PROXIES', ''));

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted Reverse Proxies (cached safely by `php artisan config:cache`)
    |--------------------------------------------------------------------------
    |
    | Read natively by Illuminate\Http\Middleware\TrustProxies. Leave empty when
    | not behind a reverse proxy, or set to `*` or a comma-separated CIDR list
    | via TRUSTED_PROXIES in `.env`.
    |
    */
    'proxies' => $raw === ''
        ? null
        : ($raw === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $raw))))),
];
