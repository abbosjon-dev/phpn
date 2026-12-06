<?php
// phpn kit (configuration): env(), config()

/** a variable of the environment or the .env file: env('APP_DEBUG', false) — "true"/"false"/"null"/"empty" are converted */
function env(string $key, mixed $default = null): mixed
{
    return \Phpn\Env::get($key, $default);
}

/**
 * config('app.name', 'default') — a value from config/*.php (dots walk nested arrays);
 * config(['app.name' => 'x']) — set values at runtime (returns null); config() — every file, evaluated
 */
function config(string|array|null $key = null, mixed $default = null): mixed
{
    if ($key === null) {
        return \Phpn\Config::all();
    }
    if (is_array($key)) {
        foreach ($key as $k => $v) {
            \Phpn\Config::set((string)$k, $v);
        }
        return null;
    }
    return \Phpn\Config::get($key, $default);
}
