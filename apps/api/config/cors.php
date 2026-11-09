<?php

/*
 * Cross-origin requests.
 *
 * An explicit list of portal origins, never '*'. With credentials allowed a
 * wildcard is refused by browsers anyway, and without credentials it would let
 * any page on the internet drive a signed-in administrator's browser against
 * this API.
 *
 * Today both portals call the API from their own Next.js server, so this does
 * not affect them. It matters the moment any portal code runs in the browser,
 * and a deployment on separate domains (admin.example, api.example) needs it
 * set before that happens rather than after a support ticket.
 */
return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://127.0.0.1:3001,http://127.0.0.1:3002,http://localhost:3001,http://localhost:3002')),
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Accept-Language', 'Authorization', 'Content-Type', 'Idempotency-Key', 'X-Request-Id', 'X-Requested-With', 'X-XSRF-TOKEN'],

    // So a browser client can read the id to quote in a support request.
    'exposed_headers' => ['X-Request-Id', 'Retry-After'],

    'max_age' => 3600,

    // Sanctum's cookie-based sessions need the browser to send credentials.
    'supports_credentials' => true,

];
