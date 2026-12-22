<?php

declare(strict_types=1);

$parseOrigins = fn (string $origins): array => array_values(array_filter(array_map('trim', explode(',', $origins))));

/*
|--------------------------------------------------------------------------
| Allowed origins per route group
|--------------------------------------------------------------------------
|
| Comma separated lists of front-end origins allowed to call each group of
| API routes. Enforced by the "cors:{group}" route middleware.
|
*/

$groups = [
    'tools' => $parseOrigins((string) env('CORS_TOOLS_ALLOWED_ORIGINS', 'https://tools.morpheus90.com')),
    'machiavelli' => $parseOrigins((string) env('CORS_MACHIAVELLI_ALLOWED_ORIGINS', '')),
];

return [

    'groups' => $groups,

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) headers
    |--------------------------------------------------------------------------
    |
    | Used by Laravel's HandleCors middleware for preflight requests and
    | response headers. Echoes back the request origin when it belongs to
    | any group; per-group access is enforced by App\Http\Middleware\Cors.
    |
    */

    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_unique(array_merge(...array_values($groups)))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Content-Type', 'Accept', 'Authorization', 'X-Requested-With', 'Application', 'X-Api-Key', 'X-Machiavelli-Pin'],

    'exposed_headers' => ['Retry-After'],

    'max_age' => 86400,

    'supports_credentials' => false,

];
