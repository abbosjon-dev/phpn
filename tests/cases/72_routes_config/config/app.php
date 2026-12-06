<?php

return [
    'name' => env('APP_NAME', 'phpn'),
    'debug' => (bool)env('APP_DEBUG', false),
    'url' => env('APP_URL', 'http://localhost'),
    'timezone' => env('APP_TIMEZONE', 'UTC'),
    'mail' => [
        'from' => env('MAIL_FROM', 'noreply@example.com'),
    ],
];
