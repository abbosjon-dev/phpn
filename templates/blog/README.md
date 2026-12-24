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

A post is a *draft*, *scheduled* or *published*. A scheduled post goes live by itself at its *Publish at* time
(UTC): every request first publishes the posts that are due, so no cron job is needed. Until then it is missing from
the home page, its address, the feeds and the sitemap; the admin opens it with *Preview*
(`/admin/posts/{id}/preview`). *Statistics* (`/admin/stats`) shows the posts per status and the most-read posts:
a post page counts a view for visitors who are not signed in and are not bots.

In the post list (`/admin`) tick several posts and choose *Publish*, *Unpublish* or *Delete*: the blog lists the
posts and asks again before it does anything (both steps are forms with the CSRF token).

For search engines the blog serves `/sitemap.xml` (the home page and every published post, with the date of its
last change; above 50,000 posts an index of `/sitemap-1.xml`, `/sitemap-2.xml`, ...) and `/robots.txt` (which keeps
crawlers out of `/admin` and names the sitemap); every page has a description, a canonical link and Open Graph tags
for link previews, and the admin, the login and drafts are marked `noindex`.

The feeds and the sitemap answer with an `ETag` (a hash of the document) and `Last-Modified`; a reader or crawler
that sends `If-None-Match` (or `If-Modified-Since`) gets `304 Not Modified` without a body. As soon as a post changes
the document, and so its ETag, changes too, and `Cache-Control: no-cache` makes clients ask again every time.

| Command | |
|---|---|
| `./__APP_NAME__` or `./__APP_NAME__ serve --port 9000` | migrate, create the first admin if there is none, serve |
| `./__APP_NAME__ migrate` | run the pending migrations only |
| `ADMIN_PASSWORD=... ./__APP_NAME__ user:create you@example.com "Your name"` | add an admin, or set a new password |
| `./__APP_NAME__ key:generate [--show]` | write an application key to `.env` (`--show`: only print a new one) |
| `./__APP_NAME__ schedule:run` | publish the scheduled posts that are due (the server does it before each request too; for a cron job) |
| `./__APP_NAME__ health` | exit 0 when the local server answers `/health` |

Settings come from the environment or a `.env` file (see `.env.example`): `BLOG_TITLE`, `DATABASE_PATH`, `HOST`,
`PORT`, `ADMIN_EMAIL`, `ADMIN_PASSWORD`, `SECURE_COOKIES`, `LOG_REQUESTS`, `APP_KEY`, `APP_PREVIOUS_KEYS`, `APP_ENV`.

`APP_KEY` signs the session cookie. `phpn new` wrote one into `.env` (which is not committed: keep the key out of
git). With `APP_ENV=production`, as in the Docker image, the blog does not start without it; otherwise a missing key
is generated into `.env` with a warning. To change the key, put the old one in `APP_PREVIOUS_KEYS` while the
sessions it signed should stay valid.

## Files

```
main.php                  the entry point: App\Cli::main($argv)
phpn.json                 the project: namespace App => src/, templates compiled into the binary
src/Cli.php               the commands (serve, migrate, user:create, key:generate, schedule:run, health)
src/Config.php            settings from the environment / .env
src/Database.php          SQLite through PDO
src/Feed.php              the RSS 2.0 (/feed.xml) and Atom (/atom.xml) feeds of the 20 newest posts, /sitemap.xml
src/Migrator.php          the schema, one migration per change
src/Post.php, Posts.php   a post; reading, validating and saving posts
src/Users.php             admin accounts (password_hash)
src/View.php, Assets.php  rendering templates; CSS and icons served from the binary
src/Http/App.php          the routes, language, login guard, CSRF checks, error pages
src/Http/*Controller.php  the pages: site (also /robots.txt), login, admin
src/Http/Session.php      sessions in the database (the cookie signed with APP_KEY)
src/Keys.php              the application key: required in production, generated in development
templates/                layout.php, home.php, post.php, login.php, error.php, admin/posts.php, admin/form.php,
                          admin/stats.php, admin/bulk.php (the bulk actions' confirmation)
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
docker run -d --name __APP_NAME__ -p 8080:8080 -v __APP_NAME__-data:/data -e APP_KEY=$(sed -n 's/^APP_KEY=//p' .env) __APP_NAME__
docker logs __APP_NAME__     # the admin password
```

The image runs with `APP_ENV=production`: pass `APP_KEY` (here the one from `.env`) and keep using the same key, or
every session ends.

The database lives on the `/data` volume. Set `ADMIN_PASSWORD` (`-e ADMIN_PASSWORD=...`) to choose the first
admin's password instead of a generated one, and `SECURE_COOKIES=1` behind HTTPS.

## Next

The tutorial that starts from this project — adding a field, a page, Docker:
<https://github.com/abbosjon-dev/phpn/blob/main/docs/tutorials/first-blog.md>
