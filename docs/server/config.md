# Configuration (config/, .env)

Settings are split in two:

- `config/*.php` — the settings themselves, with defaults. Each file returns an array; the files are compiled into
  the program.
- `.env` — values that differ per machine, and secrets. Read when the program starts; never committed
  (`.env.example` is the committed template).

```php
<?php
// config/app.php

return [
    'name' => env('APP_NAME', 'Tasks'),
    'debug' => (bool)env('APP_DEBUG', false),
    'url' => env('APP_URL', 'http://localhost:8080'),
    'mail' => [
        'from' => env('MAIL_FROM', 'noreply@example.com'),
    ],
];
```

```bash
# .env
APP_NAME="Tasks (staging)"
APP_DEBUG=true
MAIL_FROM=tasks@example.com
```

```php
config('app.name')                    // "Tasks (staging)"
config('app.mail.from')               // nested keys with dots
config('app.timezone', 'UTC')         // the default when the key is missing
config('app')                         // the whole file
config(['app.debug' => false]);       // set at runtime (tests)
config()                              // every file
\Phpn\Config::has('app.mail.from')    // true
```

A config file is evaluated the first time one of its keys is read, after `.env` has been loaded, so `env()` calls
in it see the file's values. The file name is the first part of the key: `config/services.php` →
`config('services.fcm.credentials')`.

## env()

`env('KEY', $default)` reads the environment (and so `.env`). Some values are converted:

| Value | `env()` returns |
|---|---|
| `true`, `(true)` | `true` |
| `false`, `(false)` | `false` |
| `null`, `(null)` | `null` |
| `empty`, `(empty)` | `''` |
| anything else | the string |
| not set | `$default` |

Read settings through `config()` in application code and keep `env()` inside `config/*.php`: that way every setting
has one name and one default.

## The .env file

```bash
# comments start with #
APP_NAME="My app"                  # double quotes: \n \t \" \\ escapes and ${VAR} interpolation
GREETING="Hello from ${APP_NAME}"
RAW='kept as is: ${NOT_EXPANDED}'  # single quotes: literal
export DB_URL=sqlite:app.db        # "export" is allowed (the file can be sourced by a shell)
PLAIN=text after the = sign        # unquoted: up to " #"
```

Where it is read from, the first that exists:

1. `PHPN_ENV_FILE` — a path in the environment;
2. `.env` in the working directory;
3. `.env` in the project directory the program was compiled from (so `phpn run`, `phpn test` and `phpn dev` find it).

Variables already in the real environment win — the file only fills the gaps. Deployments therefore keep working
unchanged: the systemd unit of `phpn deploy:systemd` reads `shared/.env` itself, Docker and Fly pass variables in
the environment, and CI sets them directly. The variables the file set are also visible to `getenv()`, so settings
such as `PHPN_DB`, `DATABASE_URL`, `PORT` or `APP_NAME` can live in `.env` too.

`.env` is loaded only in a project that has `config/` or a `.env` / `.env.example` file (and whenever `env()` is
called). `Phpn\Env::$file` is the file that was read, `Phpn\Env::$loaded` the variables it set;
`Phpn\Env::load('other.env')` reads another file.

!!! note "Apps"
    In an app (`main.php`) on Android, iOS or the web there is no working directory with a `.env`: put the values
    an app needs as defaults in `config/*.php`, and never ship secrets inside an app.
