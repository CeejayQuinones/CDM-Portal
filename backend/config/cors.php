<?php

$localOrigins = implode(',', [
    'http://localhost:5173',
    'http://127.0.0.1:5173',
    'http://localhost:5174',
    'http://127.0.0.1:5174',
    'http://localhost',
    'https://localhost', // Capacitor Android WebView origin.
    'capacitor://localhost',
    'null', // Electron loads the packaged renderer from file:// in local development.
]);
$isLocal = env('APP_ENV', 'production') === 'local';

$configuredOrigins = env(
    'CORS_ALLOWED_ORIGINS',
    $isLocal ? $localOrigins : '',
);

$allowedOrigins = array_values(array_filter(
    array_map('trim', explode(',', (string) $configuredOrigins)),
));

if ($isLocal) {
    $allowedOrigins[] = 'null';
    $allowedOrigins = array_values(array_unique($allowedOrigins));
}

return [
    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $allowedOrigins,

    'allowed_origins_patterns' => $isLocal ? [
        '#^http://localhost:\d+$#',
        '#^http://127\.0\.0\.1:\d+$#',
    ] : [],

    'allowed_headers' => ['*'],

    // Lets the web and desktop apps read a download's file name and whether an export was shortened.
    'exposed_headers' => ['Content-Disposition', 'X-Export-Truncated'],

    'max_age' => 600,

    'supports_credentials' => false,
];
