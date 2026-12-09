<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Laravel CORS — producción https://turismo.sogamoso.org
    |--------------------------------------------------------------------------
    |
    | Orígenes desde env para no hardcodear:
    | CORS_ALLOWED_ORIGINS (coma-separado) > FRONTEND_URL + APP_URL.
    | En local permite localhost:3000/5173 para Vite/Next.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_unique(array_filter(array_map(
        fn (string $o) => rtrim(trim($o), '/'),
        array_merge(
            explode(',', (string) env('CORS_ALLOWED_ORIGINS', '')),
            [(string) env('FRONTEND_URL', ''), (string) env('APP_URL', '')],
            [
                'https://turismo.sogamoso.org',
                'https://www.turismo.sogamoso.org',
                'http://localhost:3000',
                'http://localhost:5173',
            ]
        )
    )))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    // JWT por Authorization: no se usan cookies, sin credentials.
    'supports_credentials' => false,

];
