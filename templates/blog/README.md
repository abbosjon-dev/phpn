# __APP_TITLE__

A blog written in plain PHP and compiled by [phpn](https://github.com/abbosjon-dev/phpn) into one native binary:
posts, an admin area with login, an editor, SQLite, translations (__APP_LANGS__) and a Dockerfile. No PHP, web
server or extensions are needed where it runs.

## Run it

```bash
phpn build          # compiles main.php, src/, templates/, public/ and lang/ into ./__APP_NAME__
./__APP_NAME__      # http://127.0.0.1:8080
```

On the first start the binary creates `blog.db` (SQLite), an admin account and a welcome post, and prints the
admin's e-mail and password. Log in at `/login`, then write posts at `/admin`.

While you work on it, `phpn dev` rebuilds and restarts the server whenever a file changes; `phpn run` builds and
starts it once without keeping a binary.

Other commands: `./__APP_NAME__ help`.

| Command | |
|---|---|
| `./__APP_NAME__` or `./__APP_NAME__ serve --port 9000` | migrate, create the first admin if there is none, serve |
| `./__APP_NAME__ migrate` | run the pending migrations only |
| `ADMIN_PASSWORD=... ./__APP_NAME__ user:create you@example.com "Your name"` | add an admin, or set a new password |
| `./__APP_NAME__ health` | exit 0 when the local server answers `/health` |

Settings come from the environment or a `.env` file (see `.env.example`): `BLOG_TITLE`, `DATABASE_PATH`, `HOST`,
`PORT`, `ADMIN_EMAIL`, `ADMIN_PASSWORD`, `SECURE_COOKIES`, `LOG_REQUESTS`.

## Files

```
main.php                  the entry point: App\Cli::main($argv)
phpn.json                 the project: namespace App => src/, templates compiled into the binary
src/Cli.php               the commands (serve, migrate, user:create, health)
src/Config.php            settings from the environment / .env
src/Database.php          SQLite through PDO
src/Migrator.php          the schema, one migration per change
src/Post.php, Posts.php   a post; reading, validating and saving posts
src/Users.php             admin accounts (password_hash)
src/View.php, Assets.php  rendering templates; CSS and icons served from the binary
src/Http/App.php          the routes, language, login guard, CSRF checks, error pages
src/Http/*Controller.php  the pages: site, login, admin
src/Http/Session.php      sessions in the database
templates/                layout.php, home.php, post.php, login.php, error.php, admin/posts.php, admin/form.php
public/                   style.css, favicon.svg
lang/                     the texts: one JSON file per language (?lang=xx switches)
tests/BlogTest.php        phpn test: pages, login and the editor, without a network
```

## Test

```bash
phpn test
```

## Docker

```bash
docker build -t __APP_NAME__ .
docker run -d --name __APP_NAME__ -p 8080:8080 -v __APP_NAME__-data:/data __APP_NAME__
docker logs __APP_NAME__     # the admin password
```

The database lives on the `/data` volume. Set `ADMIN_PASSWORD` (`-e ADMIN_PASSWORD=...`) to choose the first
admin's password instead of a generated one, and `SECURE_COOKIES=1` behind HTTPS.

## Next

The tutorial that starts from this project — adding a field, a page, Docker:
<https://github.com/abbosjon-dev/phpn/blob/main/docs/tutorials/first-blog.md>
