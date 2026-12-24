# Blog: HTML site + JSON API in one native binary

A small but complete blog written in plain PHP 8.6 (no framework) and compiled by phpn into a single binary:

- posts in Markdown (rendered on the server, raw HTML escaped), slugs, tags, reading time, cover images; draft,
  scheduled (published on time without a cron job) and published, with a preview link for drafts
- a gallery per post (several pictures at once, alt texts, reordered by drag and drop or arrows) shown as a grid with
  a small lightbox (`<dialog>`, keyboard and swipes, no library)
- bulk actions in the admin's post list: publish, unpublish, delete or tag several posts, after a confirmation page
- export of every post as a ZIP of Markdown files with front matter, a JSON manifest and the images, and an import
  of such archives (idempotent by slug, checked first: sizes, safe names, images by their bytes)
- an admin statistics page: posts per status, comments waiting, the most-read posts (a view counter that skips bots
  and authors) and the comments of the last 30 days as a server-drawn SVG chart
- comments in plain text (URLs linked, everything escaped) with validation, a CSRF token, a honeypot field,
  per-client rate limiting and moderation (hold all, first-time commenters, more than N links, or none; a word
  blocklist) with a queue and bulk approve / reject / spam
- e-mail (`log` driver: `.eml` files; `smtp`: STARTTLS and AUTH; an optional database queue): the post's author about
  new comments, the commenter when approved, the admins about held comments; per-user settings and signed
  unsubscribe links
- admin login (`password_hash()`, server-side sessions in the database, signed `HttpOnly` / `SameSite` cookies, CSRF
  tokens on every form) with a post editor and a live Markdown preview
- image uploads in the editor (JPEG, PNG, WebP, GIF checked by their bytes; random file names; served with their
  type and a year of caching; resized, upright copies without metadata, served through `srcset`), autosaved drafts with a restore prompt, and two-factor authentication (TOTP with a
  QR code, recovery codes; the secrets encrypted with the application key)
- pagination, full-text search with the words marked in escaped snippets (SQLite FTS5 when available, `LIKE` /
  `ILIKE` otherwise), a tag index (`/tags`), tag pages with their own feed (`/tag/{slug}/feed.xml`), author feeds (`/authors/{slug}/feed.xml`), RSS 2.0
  (`/feed.xml`) and Atom (`/atom.xml`) feeds; feeds and sitemap with `ETag` / `Last-Modified` and `304`
- author pages (`/authors/{slug}`: bio in Markdown, links, avatar in 64 and 256 px, the author's posts), edited at
  `/admin/profile`
- search engines and link previews: `/sitemap.xml` (a sitemap index above 50,000 addresses), `/robots.txt`, canonical
  links, descriptions, Open Graph and Twitter cards, JSON-LD (`BlogPosting`, `Person`), `noindex` on the admin,
  search and drafts, and `301` from a post's old slugs
- JSON API: `/api/posts`, `/api/posts/{slug}`, Bearer-token writes, `/api/health`
- SQLite by default, PostgreSQL through `DATABASE_URL`; migrations and a seed command
- English UI with an Uzbek translation (`lang/en.json`, `lang/uz.json`; `?lang=uz`)
- bilingual posts: per-language title, slug, text, excerpt and SEO fields; Uzbek pages under `/uz/...` with a
  language switcher, `hreflang` alternates (and `x-default`), per-language RSS / Atom feeds and search, sitemap
  entries with `xhtml:link` alternates; editor tabs per language that show a missing or outdated translation
- a publishing calendar (`/admin/calendar`, month and week): drag and drop or Alt + arrow keys to reschedule, a
  form without JavaScript; times in the site's time zone (`/admin/settings`); `blog schedule:run` for cron
- an activity log (`/admin/activity`): who did what, with IP address and browser; filters, pages, CSV export, a
  retention setting and `blog activity:prune`; admin and editor roles (`/admin/users`)

Screenshots and a walk through the code: [docs/examples/blog.md](../../docs/examples/blog.md).

## Layout

```
blog/
├── blog.php            entry point: the command line (serve, migrate, seed, user:create, schedule:run, activity:prune,
│                       queue:work, mail:test, health)
├── phpn.json           name, PSR-4 autoload (Blog\ -> src/), templates compiled in
├── src/                Config, Database, Migrator, Seeder, Posts, Comments, Moderation, Mailer, Notifier, Search, Users, Markdown, Feed, View,
│                       Uploads, Multipart, Drafts, Totp, TwoFactor, QrCode, Authors, Sitemap, HttpCache, Settings,
│                       OgImage, Transfer, Zip, Locales, Translations, SiteTime, ActivityLog ...
│   └── Http/           App (routes, sessions, CSRF, errors), Router, Context, controllers
├── templates/          plain PHP templates (layout, home, post, tags, author, search, login, admin/: posts, form,
│                       comments, moderation, notifications, security, profile, stats, bulk, transfer, calendar,
│                       activity, settings, users, seo-fields), unsubscribe
├── public/             style.css, admin.js, gallery.js, favicon.svg (embedded in the binary)
├── lang/               en.json, uz.json (embedded in the binary)
├── Dockerfile          the container image (tests/blog-docker.sh checks it)
├── docker/entrypoint.c the image's `blog` command: drops root, then runs the binary
├── fly.toml            Fly.io (.github/workflows/blog-deploy.yml deploys with it)
└── .env.example
```

Templates, static files and translations are compiled into the binary: the server needs nothing next to it but
its database and the uploads directory.

## Run it

```bash
phpn build blog.php -o blog          # about a minute; the result is one ~4 MB file
./blog key:generate                  # the application key (APP_KEY) in .env (made for you in development when missing)
./blog migrate                       # creates blog.db (DATABASE_URL, default sqlite:blog.db)
./blog seed                          # demo posts and an admin account; prints a generated password
./blog serve --port 8080             # http://127.0.0.1:8080, admin at /admin
```

| Command | What it does |
|---|---|
| `./blog serve [--host H] [--port P] [--workers N] [--migrate]` | web server; `HOST`, `PORT`, `WEB_CONCURRENCY` work too |
| `./blog migrate` / `./blog migrate:status` | run / list the migrations |
| `./blog seed` | demo content; `ADMIN_EMAIL`, `ADMIN_PASSWORD` set the account (a password is generated when unset) |
| `BLOG_PASSWORD=... ./blog user:create you@example.com "Your Name"` | create an admin or reset a password (reads stdin without `BLOG_PASSWORD`) |
| `./blog user:2fa-off you@example.com` | turn off two-factor authentication of an account (lost phone and recovery codes) |
| `./blog 2fa:code <secret> [--time T]` | the TOTP code of a Base32 secret, to check an authenticator app |
| `./blog key:generate [--show] [--force] [--rotate]` | write a new `APP_KEY` to `.env` (`--show`: only print one; `--rotate`: see *Application key*) |
| `./blog secrets:reencrypt` | encrypt the stored 2FA secrets with the current `APP_KEY` (after a key rotation) |
| `./blog queue:work [--once] [--sleep 2]` | deliver the e-mails waiting in the queue (`MAIL_QUEUE=database`); `--once` for cron |
| `./blog mail:test you@example.com` | send a test e-mail through `MAIL_DRIVER` |
| `./blog health` | exit 0 when the local server answers `/api/health` (container health checks) |

Settings come from the environment or a `.env` file in the working directory (see `.env.example`):
`DATABASE_URL`, `APP_URL`, `BLOG_TITLE`, `API_TOKEN`, `POSTS_PER_PAGE`, `COMMENT_LIMIT` (`3/60`: 3 comments per
60 seconds), `COMMENT_MODERATION` (the first moderation mode: default `1`, hold all; `0`: off; changed later in the admin),
`MAIL_DRIVER` (`log` or `smtp`: e-mail notifications, see below), `MAIL_DIR` (default `storage/mail`), `MAIL_QUEUE`
(`database`: send through `queue:work`), `TRUST_PROXY`, `SECURE_COOKIES`, `UPLOAD_DIR` (default `uploads` in the working directory),
`UPLOAD_MAX_MB` (default 5), `IMPORT_MAX_MB` (default 50: the largest archive `/admin/import` takes), `VIEW_FLUSH_SECONDS` (default 10: post views are written every 10 seconds), `APP_KEY`, `APP_PREVIOUS_KEYS`, `APP_ENV` (see below).

## Application key

`APP_KEY` (`base64:` and 32 random bytes) encrypts the two-factor secrets in `users.totp_secret` and signs the
session cookie. It is made with `./blog key:generate` (into `.env`) or `./blog key:generate --show` (printed only,
for a secret store). It uses `Phpn\Encrypter` (docs/server/security.md): XChaCha20-Poly1305 with a key id and the
user id as associated data, so a database copy alone does not reveal the secrets, a secret copied to another
account does not decrypt, and a cookie whose signature is wrong is ignored before the database is asked.

- **Production** (`APP_ENV=production`, set in the container image): `serve` refuses to start without `APP_KEY`.
  A key made up at start would change on every deploy and lock everybody with 2FA out. Keep the key with your
  other secrets and back it up with the database: without it the 2FA secrets cannot be decrypted (the accounts
  then need `./blog user:2fa-off`).
- **Development** (any other `APP_ENV`): a missing key is generated, written to `.env` in the working directory
  and announced with a warning on stderr.
- **Upgrading**: migration `009_encrypt_totp_secrets` encrypts the 2FA secrets stored in plain text by earlier
  versions (and widens the column on PostgreSQL). It needs `APP_KEY` when there are such secrets, and changes
  nothing without one.

### Key rotation

When the key may have leaked, or as routine:

```bash
./blog key:generate --rotate          # new APP_KEY in .env; the old one moves to APP_PREVIOUS_KEYS
./blog secrets:reencrypt              # every 2FA secret re-encrypted with the new key
# restart the server; once every server runs with the new key, remove APP_PREVIOUS_KEYS
```

`APP_PREVIOUS_KEYS` is a comma-separated list, newest first: values made with those keys still decrypt (and a
2FA secret is re-encrypted with the current key the next time it is used), and their session cookies stay valid.
Removing the old key signs out the sessions it signed. On Fly.io:

```bash
fly secrets set APP_KEY=base64:$(openssl rand -base64 32) APP_PREVIOUS_KEYS=<the old APP_KEY>
fly ssh console -C "blog secrets:reencrypt"
fly secrets unset APP_PREVIOUS_KEYS                       # later
```

PostgreSQL:

```bash
DATABASE_URL=postgres://blog:secret@localhost:5432/blog ./blog migrate
DATABASE_URL=postgres://blog:secret@localhost:5432/blog ./blog serve
```

## Admin: images, autosave, two-factor authentication

**Images.** The editor has an *Images* panel. With JavaScript the file goes to `POST /admin/uploads`
(multipart/form-data, `X-CSRF-Token` header) and the answer's Markdown (`![name](/uploads/<name>.png)`) is put in
the text at the cursor; dropping an image on the text does the same. Without JavaScript the same form posts
normally and the editor shows the Markdown to paste.

- The type comes from the file's first bytes: JPEG, PNG, WebP or GIF, with width and height read from the headers
  (at most 12000 pixels a side). The name and the browser's Content-Type are ignored, so SVG, HTML, scripts and
  image/HTML polyglots are refused (422); files over `UPLOAD_MAX_MB` get 413.
- Files are stored in `UPLOAD_DIR` as 32 random hex digits plus the extension of the detected type (written to a
  temporary name, then renamed). The uploaded name is kept only as the image's alt text, with path and markup
  characters removed. `/uploads/<name>` serves only names recorded in the `uploads` table, with the stored type,
  `Cache-Control: public, max-age=31536000, immutable`, an `ETag`, `nosniff` and a sandboxing CSP.
- An image belongs to the post it was uploaded for (images uploaded for a new post are attached when the post is
  saved and uses them) and is deleted, file and row, with the post.
- Resized copies: JPEG and PNG images wider than 400 or 1200 pixels get `<name>-400.<ext>` and
  `<name>-1200.<ext>`, made with the GD functions (phpn's built-in image module; on PHP, ext/gd). They are turned
  upright from the EXIF orientation, scaled with area averaging and re-encoded without metadata (no EXIF, no GPS
  position; JPEG quality 82, PNG with its transparency). Post pages show `/uploads/<name>-1200.jpg` with a `srcset`
  of the copies, `sizes`, and the upright `width` / `height`, so the browser loads the smallest sharp copy and the
  page does not jump. The copies are listed in the `variants` column, served like the original, and deleted with it.
  The original is kept and served as uploaded. GIF (animations) and WebP are not resized, because phpn reads no WebP.
  Images over 40 megapixels are not decoded.

**Autosave.** Every 5 seconds (when something changed), when a field loses focus and when the tab is hidden, the
editor posts its fields to `POST /admin/drafts` (CSRF header) and shows *Draft saved at 14:03:21*. Opening the
editor again while an autosaved version differs from the saved post shows *Restore it* / *Discard it*; these are
a link and a form, so the prompt works without JavaScript, as does saving the post itself. Saving the post removes
the autosaved version.

**Two-factor authentication** (*Security* in the admin, `/admin/security`):

- *Set up* creates a 160-bit secret, kept in the session (encrypted with `APP_KEY`) and shown as a QR code (an SVG drawn by
  `src/QrCode.php`, a small QR encoder in plain PHP), as text and as the `otpauth://totp/...` URI. The first right
  code from the app turns 2FA on (RFC 6238: HMAC-SHA-1, 30-second steps, 6 digits, one step of clock drift
  either way) and shows ten recovery codes once; they are stored as SHA-256 hashes, the secret encrypted with the
  application key.
- Login: after the right password the session gets a new token and remembers the user for 5 minutes; `/login/2fa`
  asks for a code or a recovery code. A code's time step is recorded, so it cannot be used twice; a recovery code
  works once. Five wrong codes block the account's code step for 5 minutes (429 with `Retry-After`).
- New recovery codes and turning 2FA off ask for the password. Lost the phone and the codes:
  `blog user:2fa-off you@example.com` on the server.

## Admin: cover images, drafts and scheduled posts, statistics

**Cover image.** The editor form is `multipart/form-data` and has a *Cover image* field (the same checks, names,
headers and resized copies as other images). The post page shows it above the text in a `<figure>` with `srcset`,
`sizes`, `width` and `height`; the home page and the lists show the 400-pixel copy on each card, and `og:image`
uses it. Replacing or removing the cover (*Remove the cover image*) deletes the old file unless the text still uses
it; deleting the post deletes it with the post's other images. A form with errors deletes the cover it just
received.

**Status.** Every post is a *draft*, *scheduled* or *published* (migration `014_post_status_and_schedule` adds
`posts.status` and `posts.publish_at`; existing posts become *published*). A scheduled post needs *Publish at*
(UTC, `2026-05-01T09:00`, in the future; the editor shows the local time next to it). There is no cron job: before
a request is handled (not for `/assets/` and `/uploads/`), one indexed query looks for a scheduled post whose time
has come, and the posts that are due become published with `published_at` set to their scheduled time. Until then
a post is left out of the home page, its own address (404), RSS and Atom, the sitemap, search, tag and author pages,
the API and comments. Its author and admins open it at `/admin/posts/{id}/preview`: the full post page with a
*Preview* banner, `noindex` and no comment form. The API takes `status` and `publish_at` as well.

**Views.** A post page counts a view (`posts.views`, migration `016_post_views`) when the request is a plain `GET`
of a published post, nobody is signed in (authors do not count their own visits), the browser is not prefetching
(`Sec-Purpose` / `Purpose`) and the User-Agent is not empty and not a bot, crawler, spider, preview fetcher or
command-line client. A reader counts once per post per 30 minutes per server process (the key is a hash of the
address and User-Agent; nothing is stored). Counts are added up in memory and written in one statement per post
every `VIEW_FLUSH_SECONDS` (default 10; 0 writes at once), so a busy post does not write to the database on every
visit.

**Statistics** (`/admin/stats`, *Statistics* in the admin): posts per status, comments waiting for approval (a link
to the queue) and approved, the comments of the last 30 days as a bar chart, the most-read posts and the scheduled
posts with their times. The chart is an SVG drawn on the server by `src/Stats.php` (`<rect>` per day with a
`<title>` tooltip, styled from `style.css` because the CSP allows no inline styles) with a table of the same
numbers under it; the page has no chart script.

## Translations, the publishing calendar, the activity log

**Bilingual posts.** Migration `019_translations_roles_activity_log` adds `posts.excerpt`, `seo_title` and
`seo_description`, a `post_translations` table (per post and language: title, slug unique per language, text,
excerpt, SEO title and description, and the SHA-256 of the original's title and text when the translation was
saved), `users.role` and `activity_log`. English is the default language and has no prefix; the Uzbek version of a
page is under `/uz` (`/uz`, `/uz/posts/{slug}`, `/uz/tags`, `/uz/tags/{slug}`, `/uz/search`, `/uz/feed.xml`,
`/uz/atom.xml`); the prefix also sets the interface language. `/uz` lists only the translated posts, `/uz/posts/<the
English slug>` redirects to the translation, a post without one is a 404 there. Each version has its canonical
address, `<link rel="alternate" hreflang="en|uz|x-default">`, a *Read in* switcher, `og:locale` and JSON-LD
`inLanguage` with `translationOfWork` / `workTranslation`. The sitemap lists each version with `xhtml:link`
alternates; Atom entries link to the other versions with `hreflang`. Search looks only at the texts of the current
language (FTS5 over the translations, or `LIKE` / `ILIKE`). In the editor every language is a tab (WAI-ARIA tabs,
arrow keys; without JavaScript the panels are shown one under the other) with its own preview; a tab and the post
list say *Translation missing*, *outdated* (the original changed since the translation was saved) or *Translated*,
and *Mark as up to date* confirms a translation without editing it. Leaving every field of a language empty
removes its translation. The seed adds Uzbek versions of three posts (their texts are in `lang/uz.json`, `seed.*`).

**Calendar and time zone.** `/admin/calendar` shows a month (or `?view=week`) of scheduled and published posts in
the site's time zone, set at `/admin/settings` (any IANA zone; the editor shows and takes times in it too). A
scheduled post is dragged to another day, or moved with Alt + arrow keys while it has the focus; the page posts to
`/admin/calendar/reschedule` with the CSRF token in `X-CSRF-Token` and gets JSON back (the time of day is kept;
past days and published posts are refused). Each post also has a *Reschedule* form (date and time) that works
without JavaScript. Due posts are still published before requests; `blog schedule:run` does the same from cron
(each post once, also when it runs twice at the same time) and the feeds and the sitemap are made again.

**Activity log and roles.** `activity_log` records post changes (created, edited, published, taken offline,
scheduled, rescheduled, deleted, translations, bulk tags), comment moderation, settings and moderation settings,
users and roles, two-factor changes, logins (also failed ones, with the address tried), logouts, export and import
and the log's own export and pruning, each with the user (or `scheduler`, `cli`, `api`), IP address and browser.
`/admin/activity` filters by action or group, user, days and text, 50 entries a page; *Download CSV* exports the same
entries (cells that start with `=`, `+`, `-` or `@` are prefixed with `'`). Entries older than the retention
(default 90 days, 0 keeps everything) are removed by `blog schedule:run`, `blog activity:prune [--days N]` or
*Prune now*. Users are *admins* or *editors* (`blog user:create <email> [name] --role editor`, or `/admin/users`;
the last admin cannot be demoted); editors write, schedule and moderate but get a 403 on the settings, the users
and the activity log.

```bash
# cron: publish due posts and prune the activity log every minute
* * * * * DATABASE_URL=sqlite:/data/blog.db /usr/local/bin/blog schedule:run
```

## Admin: gallery, bulk actions, export and import

**Gallery.** A saved post's editor has a *Gallery* panel: choose several pictures at once (`images[]`, at most 10 a
request, 60 a post; `POST /admin/posts/{id}/gallery`). Every file goes through the same checks, names and resized
copies as other images; a refused file (wrong type, too large) is named in the message and the others are kept.
Migration `017_post_gallery` adds `uploads.gallery_position` and `uploads.alt`. Each picture has an alt text (its
file name to start with; one line, at most 300 characters, escaped on the page), a position (arrows and drag and
drop with JavaScript, numbers without) and *Remove* (the file and its copies are deleted); *Save the gallery* posts
them (`/admin/posts/{id}/gallery/save`). Deleting the post deletes its gallery. The post page shows the 400-pixel
copies in a grid (`srcset`, sizes, lazy loading); `gallery.js`, loaded only where there is a gallery, opens the
large copy in a `<dialog>` lightbox: alt text and position, previous / next, arrow keys, swipes, Escape or a click
beside the picture to close. Without JavaScript the thumbnails link to the large picture.

**Bulk actions.** The post table at `/admin` has a checkbox per post (and one for the page) belonging to the bar
above it: *Publish* (now; scheduled posts too), *Unpublish* (back to draft; the first publication date is kept),
*Delete* (with comments, images and gallery) or *Add a tag*. *Apply* posts `ids[]` to `/admin/posts/bulk`, which
answers with a page listing the posts and asking again; its button posts the same fields with `confirm=1`. Both
steps carry the session's CSRF token (419 without it). At most 200 posts at once.

**Export / import** (`/admin/transfer`). *Download the ZIP archive* (a CSRF-protected `POST /admin/export`) gives
`manifest.json` (format, version, the posts and the images with their SHA-256), `posts/<slug>.md` per post (front
matter — `title`, `slug`, `status`, `published_at`, `publish_at`, `created_at`, `updated_at`, `author`, `tags`,
`cover`, `gallery` with alt texts; each value JSON, which is YAML too — then the Markdown) and `images/<name>` (every
upload of every post). *Import* takes such an archive back:

- idempotent by slug: an existing post is updated, others created; an image the post already has (same name or same
  bytes) is not stored again; an image whose name is taken by another post is stored under a new name and the text,
  cover and gallery follow it. Importing the same archive again changes nothing;
- checked before anything is written; any problem refuses the whole archive with a list of messages (422):
  `IMPORT_MAX_MB` (413), names that are not plain relative paths (`../`, `/`, `\`, `C:`, control characters: no zip
  slip, and archive names are never used as file paths), files other than `manifest.json`, `posts/<slug>.md` and
  `images/<32 hex>.<ext>`, duplicates, encrypted or ZIP64 archives, more than 10000 entries, an entry over its limit
  (manifest 4 MB, post 1 MB, image `UPLOAD_MAX_MB`; checked before it is read, and a deflated entry is never
  inflated past its declared size, so zip bombs stop early), a wrong CRC-32, the manifest's format and version, and
  per post the title, the slug (it must match the file name), status, times, tags, text and images (in the archive,
  and a real image of their extension);
- the blog has no zlib: `src/Zip.php` writes stored entries and reads stored and deflated ones (archives made by
  `zip`, Finder, Explorer) with a small inflater in plain PHP.

## Comments, feeds and search

**Comments** are plain text: everything is escaped, blank lines make paragraphs and `http(s)://` addresses become
links (`rel="nofollow ugc noopener"`). The form carries a CSRF token like every other form; visitors have no
session, so the token is kept in a signed `HttpOnly`, `SameSite=Lax` cookie (`blog_visitor`) instead. A hidden
`website` field drops bot comments quietly, and `COMMENT_LIMIT` limits valid comments per client (not for
signed-in admins).

**Moderation** (*Admin*, *Comments*, *Settings*; migration `018_moderation_and_notifications` stores it in the
`settings` table): *hold all* comments, *hold first-time commenters* (an address without an approved comment, or no
address), *hold if links > N* (`http(s)://` and `www.` addresses, N from 0 to 50) or *off*. A word blocklist (one
word or phrase per line, whole words, any letter case) sends a comment whose text, name or e-mail contains one
straight to spam, whatever the mode, without e-mails. The queue (`/admin/comments`) has the tabs *Waiting*,
*Approved* and *Spam* and shows why a comment waits; each comment can be approved, rejected (deleted), marked as spam
(or back); tick several for *Approve*, *Reject* or *Mark as spam* from the bulk bar, which asks again first (the same
confirmation page, script and CSRF check as the posts' bulk actions). The admin header shows the number waiting as
a badge next to *Comments*. Only approved comments are shown and counted; an admin's own comments never wait.

**E-mail**: `MAIL_DRIVER=log` writes every message as an `.eml` file to `MAIL_DIR` (default `storage/mail`; the
container uses `/data/mail`); `MAIL_DRIVER=smtp` sends it with `MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION` (`tls`:
STARTTLS, `ssl`, or `none`), `MAIL_USERNAME`, `MAIL_PASSWORD` and `MAIL_FROM` (docs/server/mail.md; the server
certificate is verified, `PHPN_CA_FILE` names another CA file). `./blog mail:test you@example.com` checks the
settings. Without `MAIL_QUEUE` the message is sent during the request; with `MAIL_QUEUE=database` it is stored in
`mail_queue` and `./blog queue:work` (a second process, or `--once` from cron) sends it, retrying failures up to
five times with a growing pause. A mail failure is logged and never loses the comment.

Who gets what: the post's author about each new comment (the text, the commenter as `Reply-To`, the moderation link
when it waits); every other admin about held comments; a commenter who ticked *E-mail me when my comment is
approved*, once it is approved, in the language the comment was written in. Each admin turns the first two off at
*Admin*, *Notifications* (`/admin/notifications`). Every message has a text and an HTML part, an unsubscribe link
(`/unsubscribe?token=`, the kind and the address signed with `APP_KEY`; the page asks before it stops anything) and
`List-Unsubscribe` / `List-Unsubscribe-Post` headers for one-click unsubscribing in mail programs (RFC 8058).

**Feeds**: `/feed.xml` (RSS 2.0) and `/atom.xml` (Atom 1.0), the 20 newest published posts with full HTML, absolute
links (images and links inside posts too; `APP_URL` or the request's host), XML-escaped text without characters XML
forbids, publication and last-edit dates. Every page links both with `<link rel="alternate">`.

**HTTP caching**: the feeds (the tag and author feeds too) and the sitemap send an `ETag` and `Last-Modified` with
`Cache-Control: public, no-cache`; `If-None-Match` (which takes precedence) or `If-Modified-Since` gets `304`
without a body. Each worker keeps the documents in memory until the content changes: every change to a post, a tag,
a cover or an author profile stores a new version in `settings`, and after a deletion `Last-Modified` moves to the
time of the deletion, never back.

**Search** (`/search?q=`, and the box in the header): SQLite FTS5 when the SQLite library has it (the one phpn links
does; `migrate` prints which, `/api/health` says `fts5` or `like`), kept in sync on insert, update and delete by
triggers; otherwise `LIKE` (`ILIKE` on PostgreSQL). Every word must match as a word prefix. Results are paginated
and show the title, the tags and a snippet of the text with the words marked (`<mark>`), escaped before marking.

## API

```bash
curl localhost:8080/api/health
curl 'localhost:8080/api/posts?page=1&per_page=10&tag=web&q=search'
curl localhost:8080/api/posts/writing-posts-in-markdown

# writes need API_TOKEN (set on the server) as a Bearer token
curl -X POST localhost:8080/api/posts -H "Authorization: Bearer $API_TOKEN" -H 'Content-Type: application/json' \
     -d '{"title": "Hello", "body": "From **curl**", "tags": ["api"], "published": true}'
curl -X PATCH localhost:8080/api/posts/hello -H "Authorization: Bearer $API_TOKEN" -d '{"published": false}'
curl -X DELETE localhost:8080/api/posts/hello -H "Authorization: Bearer $API_TOKEN"
```

Errors are JSON: `401` without a valid token, `404`, `422 {"error": "Validation failed", "errors": {"title": "..."}}`.

## Authors, tags and SEO

**Authors**: every user has a page at `/authors/{slug}` with the display name, a bio in Markdown (HTML stays text),
up to five `http(s)` links, an avatar and their published posts (paginated). *Admin*, *Profile* edits your own: the
avatar can be JPEG, PNG, WebP or GIF; the blog keeps only two square copies cut from the middle (64 and 256 pixels,
upright, without metadata). Migration `012_author_profiles` gives existing users a unique slug from their name.

**Tags** are edited in the post editor (comma-separated). `/tags` lists them with their number of posts,
`/tags/{slug}` is paginated and has an RSS feed, `/tag/{slug}/feed.xml` (also at `/tags/{slug}/feed.xml`), linked in
the page's head; it lists published posts only (a tag with drafts only has no feed: 404). Every author page has
one too, `/authors/{slug}/feed.xml`. A tag's slug is made once and stays; names
that make the same slug get `-2`, `-3`... (`C` and `C++`); `PHP` and `php` are the same tag.

**SEO**: `/sitemap.xml` lists the home page, the tags, the authors and the published posts with `<lastmod>`; above
50,000 addresses (the protocol's limit) it is an index of `/sitemap-1.xml`, `/sitemap-2.xml`... `/robots.txt` keeps crawlers out of `/admin`
and names the sitemap. Every page has a description, a canonical link (`APP_URL` or the request's host), Open Graph
and Twitter card tags (`og:image`: the post's first uploaded image, the author's avatar, or `/og-image.png`, drawn by
the binary) and JSON-LD (`BlogPosting`, `Person`); the admin, the login, search results, errors and drafts are
`noindex`. When a post's slug changes, the old one is kept (`post_slugs`, migration `013_post_slug_history`) and
`/posts/<old>` redirects with `301`. Set `APP_URL` in production so these absolute URLs use your domain.

## Tests

`php tests/blog.php` (from the repository root) builds the binary, migrates and seeds a temporary database, starts
the server on a free port and checks the pages, search, comments, login and CSRF, the admin, the API, RSS and the
health check over HTTP. That includes comments (the visitor CSRF token, every moderation mode, the blocklist,
bulk approve / reject / spam, escaping and linking), e-mail (the `.eml` files, the author, approval and held-comment
messages, notification settings, signed and forged unsubscribe links, SMTP with STARTTLS and AUTH against a fake
server written in PHP, `tests/blog-fake-smtp.php`, never a real one; the queue and its retries), HTTP caching (ETag,
`304`, a new document after a change), both feeds (well-formed per DOMDocument, escaping, the 20-post limit, updated
dates, `304`), search (marks, snippets, pagination, the index following creates, updates and deletes, the `LIKE`
fallback), uploads (every accepted type, malicious files such as SVG, HTML, polyglots
and oversized or traversal-named files being refused, caching headers, deletion with the post, the resized copies:
EXIF orientation applied, metadata stripped, PNG transparency kept, `srcset` on the post page), autosave and its
restore prompt, the tag and author feeds (no drafts, scheduled or unpublished posts), the gallery (several files at
once, refused files, order, escaped alt texts, the lightbox script, deletion with the post), export and import
(round trip, idempotence, taken image names, deflated archives, zip-slip names, oversized archives and entries, zip
bombs, damaged entries, invalid front matter, CSRF), bulk actions (confirmation step, CSRF, every action), the SEO features (the sitemap validated against the sitemaps.org schema with DOMDocument, the
sitemap index above 50,000 addresses, meta tags and JSON-LD of a hostile title parsed back and checked, `noindex`,
301 redirects after slug changes), tags (index, pagination, per-tag feed, unique and stable slugs), author pages and
profile editing (escaped Markdown bio, link validation, square avatar copies), and two-factor authentication: the RFC 6238 test vectors, enrolment, login with a code and with
recovery codes, replay, rate limiting and turning it off. The application key: the secret stored encrypted, signed
session cookies (a wrong signature or a bare token is no session), no start in production without `APP_KEY`, a key
generated in development, migration 009 encrypting plain secrets, and a key rotation with `secrets:reencrypt`.
Translations (the `/uz` pages, hreflang, the switcher, the Uzbek feeds, sitemap alternates, search per language, the
editor's tabs, validation, outdated and confirmed states), the calendar (month and week, drag and drop with and
without the CSRF token, the form, past days, the site time zone), `schedule:run` (once, then nothing; the feed made
again), the activity log (what earlier steps logged, filters, pages, CSV with neutralised formulas, pruning) and
roles (editors get 403, the last admin stays). `--pgsql postgres://user:pass@host/db` repeats the database checks on PostgreSQL. CI runs
both.

## Docker

From this directory (phpn is fetched from GitHub), or from a phpn checkout with that checkout as phpn:

```bash
docker build -t phpn-blog .                                                      # examples/blog
docker build --build-context phpn=. -t phpn-blog examples/blog                   # repository root (what CI does)

docker volume create blog-data
key=$(docker run --rm phpn-blog key:generate --show)                            # APP_KEY: keep it safe
docker run --rm -v blog-data:/data phpn-blog migrate                             # the tables (serve --migrate too)
docker run --rm -v blog-data:/data -e ADMIN_PASSWORD=choose-a-long-one phpn-blog seed   # demo posts + admin
docker run -d --name blog -p 8080:8080 -v blog-data:/data -e APP_KEY="$key" -e API_TOKEN=$(openssl rand -hex 32) phpn-blog
curl localhost:8080/api/health
docker exec blog blog migrate:status                                             # commands in the running container
echo 'a-long-password' | docker exec -i blog blog user:create you@example.com "Your Name"
```

The image (about 55 MB on disk, 15 MB compressed):

- **build stage** (`debian:bookworm-slim`): PHP, gcc and the library headers; `phpn build blog.php` makes the
  binary, `ldd` lists the shared libraries it needs (SQLite, PCRE2, libpq and libpq's own Kerberos/LDAP/SASL
  dependencies) and they are copied next to it.
- **run stage** (`gcr.io/distroless/base-debian12`): glibc, OpenSSL and CA certificates only, no shell or package
  manager, plus the copied libraries and the binary (`/app/blog`). Templates, CSS and translations are inside it.
- **user**: the blog always runs as uid 65532. The container starts as root only for `/usr/local/bin/blog`
  ([docker/entrypoint.c](docker/entrypoint.c), a few lines of C), which hands `/data` and the database files in it
  to 65532, drops root and runs `/app/blog`. That is what makes a volume that is mounted root-owned (Fly.io does
  this) usable, and keeps `docker exec <c> blog seed` (root by default) from leaving files the server cannot
  write. `docker run --user 65532:65532` works too; it skips the hand-over.
- **data**: `DATABASE_URL=sqlite:/data/blog.db` and `UPLOAD_DIR=/data/uploads` on the `/data` volume, so the
  database and the uploaded images survive new containers; `blog serve --migrate` (the default command) runs
  pending migrations before it listens on `0.0.0.0:8080`. With PostgreSQL and several machines, put
  `UPLOAD_DIR` on storage they share.
- **health**: `HEALTHCHECK` runs `/app/blog health` (a request to `/api/health`); `docker stop` sends SIGTERM and
  the server finishes the requests in progress and exits with 0.

Behind a TLS-intercepting proxy, add `--secret id=ca,src=/path/to/ca.crt` (and `--build-arg HTTPS_PROXY=...`).

### Smoke test

`tests/blog-docker.sh` (from the repository root) checks the image against a real Docker engine: `migrate` and
`seed` on a named volume, `/`, a post page, `/api/health`, `/feed.xml`, `/atom.xml`, an API write with and without the token,
that every process in the container runs as 65532, the Docker health check, `docker exec`, an image upload through
the admin (and an SVG refused, and a wider PNG getting its resized copy), data and images surviving `docker restart` and a new container on the same volume,
a clean exit on SIGTERM, and a fresh root-owned volume.

```bash
tests/blog-docker.sh --build                 # builds phpn-blog:test from the checkout, then runs the checks
tests/blog-docker.sh --image phpn-blog       # checks an image built before
```

CI runs it on every push (`blog-docker` in `.github/workflows/ci.yml`).

## Deploy to Fly.io

`fly.toml` is ready: app `phpn-blog` (change it to a name of your own), region `fra`, a volume `blog_data` mounted at
`/data` for SQLite, and an HTTP health check on `/api/health`.

### From GitHub Actions

`.github/workflows/blog-deploy.yml` runs on demand (Actions, *blog-deploy*, *Run workflow*) and on tags named
`blog-v*`. It builds the image with phpn from the same commit, runs `tests/blog-docker.sh` against it and then:

- without a `FLY_API_TOKEN` repository secret: stops there (the checked image is kept as a workflow artifact);
- with it: creates the app if it does not exist yet, validates `fly.toml`, creates the `blog_data` volume once,
  pushes the checked image to `registry.fly.io` and runs `flyctl deploy --image ... --ha=false`, then waits for
  `https://<app>.fly.dev/api/health`.

Settings (repository *Settings*, *Secrets and variables*, *Actions*); nothing secret is in the repository:

| Name | Kind | |
|---|---|---|
| `FLY_API_TOKEN` | secret | `fly tokens create deploy --app <app>` (or an org token if the workflow creates the app) |
| `BLOG_API_TOKEN` | secret | optional: becomes the app's `API_TOKEN` secret (API writes) |
| `BLOG_APP_KEY` | secret | optional: becomes the app's `APP_KEY` secret; without it an app with no `APP_KEY` gets a generated one |
| `BLOG_FLY_APP` | variable | the app name (default `phpn-blog`) |
| `BLOG_FLY_ORG` | variable | the organization a new app is created in (default `personal`) |
| `BLOG_APP_URL` | variable | optional: `APP_URL`, absolute links in the RSS feed |

### From your machine

From this directory (flyctl builds the Dockerfile, with phpn from GitHub):

```bash
fly launch --no-deploy --copy-config --name your-blog     # creates the app from fly.toml
fly volumes create blog_data --size 1 --region fra        # the SQLite volume (one machine)
fly secrets set APP_KEY=base64:$(openssl rand -base64 32) # required: the application key (2FA secrets, cookies)
fly secrets set API_TOKEN=$(openssl rand -hex 32)         # enables API writes
fly secrets set APP_URL=https://your-blog.fly.dev         # absolute links in RSS (optional)
fly deploy --ha=false                                     # builds the image, migrates on start
curl https://your-blog.fly.dev/api/health

# the admin account and demo posts (prints a generated password); `blog` drops to the app user by itself
fly ssh console -C "blog seed"
# or only an account (the password is read from the terminal)
fly ssh console --pty -C "blog user:create you@example.com Admin"
```

To deploy the image built from your own phpn checkout instead, build it locally and push it:

```bash
docker build --build-context phpn=/path/to/phpn -t registry.fly.io/your-blog:v1 .
fly auth docker && docker push registry.fly.io/your-blog:v1
fly deploy --image registry.fly.io/your-blog:v1 --ha=false
```

Secrets are passed as environment variables; never put them in `fly.toml`. A volume belongs to one machine, so with
SQLite run exactly one (`--ha=false`). To scale out, use PostgreSQL: `fly secrets set DATABASE_URL=postgres://...`
(for example a Fly Postgres or another managed database), run `fly ssh console -C "blog migrate"` once and remove
the `[[mounts]]` section.
