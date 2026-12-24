# Tutorial: your first blog

From nothing to a running blog in one native binary, step by step: install phpn, generate a blog with
`phpn new blog`, run it, add a field to the posts, add a page, then ship it as a binary and as a Docker image.
Every command below was run as written, and the output shown is what it printed.

You need to know a little PHP. You do not need a web server, PHP extensions or a framework: the blog is plain PHP
(PDO, sessions in SQLite, PHP templates), and phpn compiles all of it, templates and CSS included, into one file.

![The starter blog: posts with tags](../screenshots/tutorial-first-blog.png)

## 1. Install phpn

phpn needs PHP 8.1+ (to run the compiler), a C compiler and the SQLite and PCRE2 headers. On Debian or Ubuntu:

```bash
sudo apt install php-cli php-mbstring gcc libpcre2-dev libsqlite3-dev
```

Other systems: [Installation](../getting-started.md#requirements). Then get phpn and put `bin/` on your `PATH`:

```bash
git clone https://github.com/abbosjon-dev/phpn
cd phpn
export PATH="$PWD/bin:$PATH"     # add this line to ~/.bashrc to keep it
phpn --version
```

```
phpn 0.1.0 (PHP 8.6.0)
```

`phpn doctor` checks the toolchains and prints the command that fixes anything missing. For this tutorial the
`all` and `native` lines must say `ok`:

```
TARGET   CHECK                           DETAIL
all      php                       ok    8.3.6 (/usr/bin/php8.3)
all      php extensions            ok    tokenizer, json, mbstring

native   C compiler                ok    /usr/bin/cc 13.3.0
native   pcre2                     ok    -lpcre2-8 — preg_* (always linked)
native   sqlite3                   ok    -lsqlite3 — PDO 'sqlite:' and db()
```

## 2. Generate the blog

Go to the directory where your projects live (outside the phpn checkout) and run:

```bash
phpn new blog myblog
```

```
Blog created: myblog
  .dockerignore
  .env
  .env.example
  Dockerfile
  README.md
  .gitignore
  lang/en.json
  lang/uz.json
  main.php
  phpn.json
  public/favicon.svg
  public/style.css
  src/Assets.php
  src/Cli.php
  src/Config.php
  src/Database.php
  src/Feed.php
  src/Http/AdminController.php
  src/Http/App.php
  src/Http/AuthController.php
  src/Http/Context.php
  src/Http/Router.php
  src/Http/Session.php
  src/Http/SiteController.php
  src/Keys.php
  src/Migrator.php
  src/Post.php
  src/Posts.php
  src/Users.php
  src/View.php
  templates/admin/bulk.php
  templates/admin/form.php
  templates/admin/posts.php
  templates/admin/stats.php
  templates/error.php
  templates/home.php
  templates/layout.php
  templates/login.php
  templates/post.php
  tests/BlogTest.php

Next steps:
  cd myblog
  phpn build                # compiles the blog into one binary: ./myblog
  ./myblog                  # http://127.0.0.1:8080 (the admin password is printed on the first start)
  phpn test                 # runs tests/BlogTest.php
  docker build -t myblog .  # the container image

Tutorial: https://github.com/abbosjon-dev/phpn/blob/main/docs/tutorials/first-blog.md
```

Options (`phpn new --help`):

| Option | |
|---|---|
| `--name "My blog"` | the site title (default: from the directory name, here *Myblog*) |
| `--lang en,uz` | the languages to include; the first one is the default (`--lang en` for English only) |
| `--no-docker` | no `Dockerfile` / `.dockerignore` |

The directory name is also the name of the binary.

What is where:

| Path | What it does |
|---|---|
| `main.php` | the entry point: `exit(App\Cli::main($argv));` |
| `phpn.json` | the project: classes `App\...` in `src/`, and the templates to compile in |
| `src/Cli.php` | the commands of the binary: `serve` (the default), `migrate`, `user:create`, `key:generate`, `schedule:run`, `health` |
| `src/Keys.php` | the application key (`APP_KEY` in `.env`) that signs the session cookie |
| `src/Migrator.php` | the database schema, one migration per change |
| `src/Post.php`, `src/Posts.php` | a post; loading, validating and saving posts |
| `src/Http/App.php` | the routes, plus what every request goes through: language, login guard, CSRF check, error pages |
| `src/Http/SiteController.php` | the public pages, the feeds (`/feed.xml`, `/atom.xml`) and the sitemap (`/sitemap.xml`; all three in `src/Feed.php`), `/robots.txt`; `AuthController` logs in and out, `AdminController` is the editor (draft, scheduled or published; a preview link for posts that are not public yet) and `/admin/stats` (posts per status, the most read posts) |
| `templates/` | plain PHP templates: `layout.php` wraps every page |
| `public/style.css` | the look; served from inside the binary |
| `lang/en.json`, `lang/uz.json` | every text of the site, per language (`?lang=uz` switches) |
| `tests/BlogTest.php` | tests that call the app without a network |

## 3. Build and run it

```bash
cd myblog
phpn build
./myblog
```

`phpn build` prints nothing when it succeeds (about ten seconds the first time) and leaves `./myblog`, a 1.3 MB
program. On its first start it creates the SQLite database `blog.db`, an admin account with a generated password
and a welcome post:

```
Migrated: 001_create_users, 002_create_posts, 003_create_sessions, 004_post_status_and_schedule, 005_post_views
Admin account: admin@example.com / password: 60104f749744 (generated: write it down)
Listening on http://127.0.0.1:8080 (Ctrl+C to stop)
GET / 200 0.89ms
GET /posts/hello-world 200 0.58ms
```

Your password will differ. Open <http://127.0.0.1:8080>, click **Log in**, sign in with that e-mail and password
and you land on **Admin**: the list of posts, **+ New post**, and per post *View* and *Delete*. Click a title to edit
it. Untick *Published* to make a post a draft: drafts are hidden from visitors but you still see them.

![The admin](../screenshots/tutorial-first-blog-admin.png)

`./myblog help` lists the other commands:

```
Usage: myblog [command]

  serve [--host 127.0.0.1] [--port 8080]
               (the default) migrate the database, create the first admin if there is none, start the server
  migrate      run the pending database migrations
  user:create <email> [name]
               create an admin, or set a new password (read from ADMIN_PASSWORD or the terminal)
  key:generate [--show]
               write a new application key (APP_KEY) to .env when it has none; --show only prints one
  schedule:run
               publish the scheduled posts that are due (the server also does it before each request; for cron)
  health [--port 8080]
               exit 0 when the server on this machine answers /health (container health checks)

Settings come from the environment or a .env file: BLOG_TITLE, DATABASE_PATH (blog.db), HOST, PORT,
ADMIN_EMAIL, ADMIN_PASSWORD, SECURE_COOKIES, LOG_REQUESTS, APP_KEY, APP_ENV.
```

Copy lines from `.env.example` to `.env` to change the title, the port or the database file. `phpn new` created
`.env` with a new application key (`APP_KEY`, which signs the session cookie); `.gitignore` keeps it out of git. While you edit code, `phpn dev`
rebuilds and restarts the server on every save; stop `./myblog` first (Ctrl+C), since both use port 8080.

The project comes with tests. They build the app and call it directly, with an in-memory database:

```bash
phpn test
```

```
tests/BlogTest.php
  ✓ home page and a missing post
  ✓ the admin needs a login
  ✓ log in, write a post, see it on the home page
  ✓ slugs come from the title
  ✓ sitemap, robots.txt and the meta tags of a post
  ✓ drafts and scheduled posts stay hidden until their time; views and statistics
  ✓ bulk actions: a confirmation step, then publish and delete

Tests: 8 passed, 0 failed (2.5s)
```

## 4. Add a field: tags

Posts get a `tags` field — "php, docker" — edited in the admin and shown under the post. A new field touches four
places: the database, the `Post` class, the list of editable fields, and the templates (plus its label in each
language).

**The database.** Never change a migration that already ran: add a new one at the end of the list in
`src/Migrator.php`, after `005_post_views`:

```php
            '006_add_tags_to_posts' => static fn (Database $db) => $db->pdo->exec(
                "ALTER TABLE posts ADD COLUMN tags VARCHAR(200) NOT NULL DEFAULT ''"
            ),
        ];
```

**The class.** In `src/Post.php`, add the property after `$updatedAt`, read it in `fromRow()`, and add a helper
that splits the text into a list:

```php
        public string $updatedAt,
        public string $tags = '',
    ) {
```

```php
            updatedAt: (string)$row['updated_at'],
            tags: (string)$row['tags'],
        );
```

```php
    /** "php, docker" -> ['php', 'docker'] */
    public function tagList(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $this->tags))));
    }
```

**The editable fields.** `Posts::FIELDS` in `src/Posts.php` lists the columns the admin form saves, with their
validation rules. The controller and the validation read this list, so one line is enough:

```php
    public const FIELDS = [
        'title' => 'required|max:200',
        'body' => 'required|max:50000',
        'tags' => 'max:200',
    ];
```

**The editor.** In `templates/admin/form.php`, add an input before the *body* label:

```php
  <label><?= t('field.tags') ?>
    <input name="tags" value="<?= $this->e($values['tags']) ?>" placeholder="php, docker"<?= $invalid('tags') ?>>
    <?= $error('tags') ?>
  </label>
```

**The post page.** In `templates/post.php`, list the tags before `</article>` (the CSS already has `.tags` and
`.tag`):

```php
  <ul class="tags">
    <?php foreach ($post->tagList() as $tag): ?>
      <li class="tag">#<?= $this->e($tag) ?></li>
    <?php endforeach ?>
  </ul>
```

**The label.** Add a `tags` key to the `field` section of each language file — `lang/en.json`:

```json
  "field": {
    "title": "Title",
    "body": "Text",
    "tags": "Tags"
  },
```

and `lang/uz.json`:

```json
    "body": "Matn",
    "tags": "Teglar"
```

Rebuild and start it again. The binary runs only the new migration; the posts and the admin account stay:

```bash
phpn build
./myblog
```

```
Migrated: 006_add_tags_to_posts
Listening on http://127.0.0.1:8080 (Ctrl+C to stop)
```

Edit a post in the admin: the form has a **Tags** field. Save "php, docker" and the post page shows `#php #docker`.
More than 200 characters gives *"Tags may have at most 200 characters."*, from the rule you added.

## 5. Add a page: About

A page is a route, a controller method, a template and its texts.

**The template**, a new file `templates/about.php`:

```php
<?php
/** @var App\View $this */
?>
<article class="post">
  <h1><?= t('about.title') ?></h1>
  <div class="prose"><?= $this->paragraphs(t('about.body')) ?></div>
</article>
```

`phpn.json` already compiles every `templates/*.php` into the binary, so there is nothing to register.

**The controller.** In `src/Http/SiteController.php`, add a method (before `asset()`):

```php
    public function about(Context $c): Response
    {
        return $this->view->page($c, 'about', ['title' => t('about.title')]);
    }
```

**The route.** In `src/Http/App.php`, next to the other public pages:

```php
        $r->get('/posts/{slug}', $site->show(...));
        $r->get('/about', $site->about(...));
```

**The menu.** In `templates/layout.php`, after the *Home* link:

```php
      <a href="/about"<?= $path === '/about' ? ' aria-current="page"' : '' ?>><?= t('about.title') ?></a>
```

**The texts**, a new section at the top of `lang/en.json` (before `"post"`):

```json
  "about": {
    "title": "About",
    "body": "This blog is written in PHP and compiled into one native binary."
  },
```

and of `lang/uz.json`:

```json
  "about": {
    "title": "Blog haqida",
    "body": "Bu blog PHP’da yozilgan va bitta native dasturga kompilyatsiya qilingan."
  },
```

`phpn build`, `./myblog`, and <http://127.0.0.1:8080/about> shows the page; `?lang=uz` shows it in Uzbek. Run
`phpn test` again: the four tests still pass.

## 6. Ship the binary

`phpn build` already optimizes (`-O2`), so `./myblog` is the release. Templates, CSS, the icon and the texts are
inside it; next to it, it needs only glibc and the SQLite and PCRE2 libraries (Debian and Ubuntu:
`libsqlite3-0`, `libpcre2-8-0`, usually installed already):

```bash
ldd myblog
```

```
	linux-vdso.so.1 (0x00007f837f1d1000)
	libm.so.6 => /lib/x86_64-linux-gnu/libm.so.6 (0x00007f837f0d4000)
	libpcre2-8.so.0 => /lib/x86_64-linux-gnu/libpcre2-8.so.0 (0x00007f837f03a000)
	libsqlite3.so.0 => /lib/x86_64-linux-gnu/libsqlite3.so.0 (0x00007f837eed2000)
	libc.so.6 => /lib/x86_64-linux-gnu/libc.so.6 (0x00007f837ec00000)
	/lib64/ld-linux-x86-64.so.2 (0x00007f837f1d3000)
```

Copy `myblog` to the server and start it with `HOST=0.0.0.0` and the `APP_KEY` from your `.env` (or behind a reverse proxy, which is where HTTPS
belongs: then also set `SECURE_COOKIES=1`). For a service that restarts with the machine, see
[Deploying a server: systemd](../deploy/server.md#systemd-your-own-server).

## 7. Build a Docker image

The generated `Dockerfile` compiles the blog in a Debian stage (phpn comes from GitHub) and copies the binary and
the two libraries it needs into a distroless image that runs as an unprivileged user:

```bash
docker build -t myblog .
docker run -d --name myblog -p 8080:8080 -v myblog-data:/data -e APP_KEY=$(sed -n 's/^APP_KEY=//p' .env) myblog
docker logs myblog
```

The image runs with `APP_ENV=production`, so it does not start without `APP_KEY`; here it gets the key from `.env`
(the `.dockerignore` keeps `.env` itself out of the image).

```
Migrated: 001_create_users, 002_create_posts, 003_create_sessions, 004_post_status_and_schedule, 005_post_views, 006_add_tags_to_posts
Admin account: admin@example.com / password: 5b983d985f36 (generated: write it down)
Listening on http://0.0.0.0:8080 (Ctrl+C to stop)
```

The database is on the `myblog-data` volume, so it survives `docker restart myblog` and new containers. The image
is about 38 MB, and Docker checks it with `myblog health`:

```bash
docker ps --filter name=myblog --format '{{.Names}}  {{.Status}}'
```

```
myblog  Up 12 seconds (healthy)
```

Pass `-e ADMIN_PASSWORD=...` to `docker run` to choose the first admin's password. To build with your own phpn
checkout instead of the one on GitHub: `docker build --build-context phpn=/path/to/phpn -t myblog .`.

## 8. Other targets: Android and the browser

phpn compiles the same code for other platforms. The blog is a server, so what makes sense depends on the target.

**Android / ARM64.** `--target android-arm64` makes a static ARM64 binary (no libraries needed at all), which runs
on an Android phone or tablet, for example from a terminal app, and on ARM64 Linux:

```bash
phpn build --target android-arm64 -o myblog-arm64
file myblog-arm64
```

```
myblog-arm64: ELF 64-bit LSB executable, ARM aarch64, version 1 (SYSV), statically linked, with debug_info, not stripped
```

On an x86 machine you can try it through qemu (`apt install qemu-user-static`):

```bash
qemu-aarch64-static ./myblog-arm64 --port 8081
```

```
Listening on http://127.0.0.1:8081 (Ctrl+C to stop)
```

and from a second terminal:

```bash
curl http://127.0.0.1:8081/health
```

```
{"status":"ok","posts":1}
```

**The browser.** `--target web` compiles PHP to WebAssembly, but a browser cannot listen on a port, so the blog's
server has no web build: [the web target](../platforms/web.md) is for apps and programs. Browsers are the blog's
clients. For a native reader app (desktop, Android, web) next to a blog server, see the
[blog with a reader app tutorial](blog.md) (`phpn new myblog --template blog-reader`).

## Next

- [Tutorial: a blog with a reader app](blog.md) — the `blog-reader` template: Markdown, comments, RSS, an API and an app
- [examples/blog](https://github.com/abbosjon-dev/phpn/tree/main/examples/blog) — the full version of this starter:
  search, comments, rate limits, PostgreSQL, a JSON API, Fly.io deployment
- [Commands](../cli.md) · [Deploying a server](../deploy/server.md) · [Platforms](../platforms/android.md)
