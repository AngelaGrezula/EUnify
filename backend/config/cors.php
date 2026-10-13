<?php
return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    // The Vite dev server and Expo both need to reach the API.
    'allowed_origins' => ['http://localhost:5173', 'http://127.0.0.1:5173', '*'],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
