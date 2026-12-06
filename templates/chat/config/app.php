<?php
// config('app.name') — every config/*.php file returns an array; env() reads .env and the environment

return [
    'name' => env('APP_NAME', '__APP_TITLE__'),
    'env' => env('APP_ENV', 'production'),
    'debug' => (bool)env('APP_DEBUG', false),
    'url' => env('APP_URL', 'http://localhost:8080'),
];
