<?php
// config('app.name') — values come from .env / the environment through env(), with the defaults below

return [
    'name' => env('APP_NAME', 'Tasks'),
    'env' => env('APP_ENV', 'production'),
    'debug' => (bool)env('APP_DEBUG', false),
    'url' => env('APP_URL', 'http://localhost:8080'),
    // SQLite file (or a DSN); PHPN_DB in the environment overrides it (deployments)
    'database' => env('DB_DATABASE', 'tasks.db'),
];
