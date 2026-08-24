<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | The mobile (React Native / Expo) client does not enforce browser CORS
    | restrictions, so no permissive "Access-Control-Allow-Origin: *" is used.
    | This configuration only relaxes CORS for requests that match the API paths
    | below, and only for origins explicitly listed in CORS_ALLOWED_ORIGINS.
    |
    | The existing web application's behavior is intentionally left unchanged:
    | the web routes are not matched by these "paths", so no CORS headers are
    | added to ordinary browser page loads.
    |
    */

    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    /*
    | The origins permitted to make cross-origin API requests. Keep this list
    | explicit and narrow. Add your mobile build / staging / production hosts
    | (or dashboard hosts) here rather than using "*".
    */
    'allowed_origins' => array_values(array_filter(
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:3000,http://localhost:19000'))
    )),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Content-Type', 'Authorization', 'X-Requested-With', 'X-XSRF-TOKEN'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];