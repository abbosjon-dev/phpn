# Example app: a blog

[`examples/blog`](https://github.com/abbosjon-dev/phpn/tree/main/examples/blog) is a realistic web application in
plain PHP — no framework, no phpn project conventions — compiled into **one native binary**: a server-rendered site,
an admin area and a JSON API, on SQLite or PostgreSQL, ready to deploy with Docker or Fly.io.

![The home page](../screenshots/blog-home.png)

| | |
|---|---|
| Posts | Markdown rendered on the server (raw HTML escaped, safe links only), slugs, tags, reading time, cover images; draft / scheduled / published with a preview link |
| Comments | plain text with linked URLs, validation, CSRF token, honeypot, rate limit (`COMMENT_LIMIT=3/60`), moderation (hold all / first-time commenters / more than N links / off, a word blocklist), a queue with bulk approve / reject / spam |
| Mail | `log` (`.eml` files in `storage/mail`) or `smtp` (STARTTLS, AUTH) drivers, an optional database queue (`./blog queue:work`); e-mails to the author, the commenter on approval and the admins about held comments; per-user settings, signed unsubscribe links |
| Admin | login with `password_hash()`, server-side sessions, CSRF tokens on every form, editor with live preview, statistics (`/admin/stats`) |
| Editor | image uploads (type checked by the bytes, random names), autosaved drafts with a restore prompt |
| 2FA | TOTP (RFC 6238) with a QR code drawn in PHP, recovery codes, rate-limited code step |
| Browsing | pagination, a tag index (`/tags`) and tag pages with their own RSS feed, full-text search with marked snippets (SQLite FTS5, otherwise `LIKE` / `ILIKE`) |
| Authors | a public page per author (`/authors/{slug}`): name, bio in Markdown, links, avatar (square 64 / 256 px copies), their posts; edited at `/admin/profile` |
| SEO | `/sitemap.xml` (an index of parts above 50,000 addresses), `/robots.txt`, canonical links, descriptions, Open Graph and Twitter cards, JSON-LD (`BlogPosting`, `Person`), `noindex` where it belongs, 301 from old post slugs |
| Feeds | RSS 2.0 (`/feed.xml`) and Atom (`/atom.xml`): the 20 newest posts, absolute links; feeds and sitemap cached with `ETag` + `Last-Modified` and `304` |
| API | `GET /api/posts`, `GET /api/posts/{slug}`, `POST/PUT/PATCH/DELETE` with a Bearer token, `/api/health` |
| Database | SQLite by default, PostgreSQL via `DATABASE_URL`; `./blog migrate`, `./blog seed` |
| Languages | English, Uzbek (`lang/*.json`, `?lang=uz`) |

## Build and run

```bash
cd examples/blog
phpn build blog.php -o blog
./blog migrate && ./blog seed       # prints the admin password it generated
./blog serve --port 8080 --workers 2
```

The binary is about 4 MB and needs nothing next to it but its database: the templates, the stylesheet, the
JavaScript and the translations are compiled in.

## How it is put together

```
blog.php                  exit(Blog\Cli::main($argv));
src/Cli.php               serve | migrate | seed | user:create | user:2fa-off | 2fa:code | queue:work | mail:test | health
src/Http/App.php          routes + what applies to every request: language, session, admin guard, CSRF, errors
src/Http/*Controller.php  Site, Auth, Admin, Security, Api
src/Uploads.php           image checks (magic bytes, dimensions), random names, UPLOAD_DIR; Multipart.php parses bodies
src/Totp.php, TwoFactor.php, QrCode.php   RFC 6238 codes, recovery codes, a QR encoder that draws SVG
src/Authors.php, Sitemap.php, OgImage.php   author profiles, /sitemap.xml, the default link preview picture
src/Moderation.php, Settings.php            moderation modes and blocklist, settings stored in the database
src/Mailer.php, Notifier.php                log / smtp drivers and the mail queue; who gets which e-mail, unsubscribe tokens
src/HttpCache.php         ETag / Last-Modified / 304 for the feeds and the sitemap
src/Posts.php ...         queries and validation on PDO (Database: SQLite / PostgreSQL)
templates/*.php           plain PHP templates
```

`phpn.json` maps the `Blog\` namespace to `src/`, so classes need no `require`. The server is phpn's
[HTTP server](../server/http-server.md) with a single middleware that hands every request to the application:

```php
$server = new Server();
$server->use(static function (Request $r) use (&$app, $config) {
    $app ??= new App($config, new Database($config->databaseUrl));   // per worker process, after the fork
    return $app->handle($r);
});
$server->listen($host, $port, workers: $workers);
```

### Templates

Templates are ordinary PHP files rendered with `extract()` + `include`. The path is computed at run time, so phpn
compiles in every file under `templates/` ([dynamic include](../language/eval-include.md)) and the variables
`extract()` makes are visible to the included file:

```php
private function render(string $__template, array $__data): string
{
    extract($__data, EXTR_SKIP);
    ob_start();
    include __DIR__ . '/../templates/' . $__template . '.php';
    return (string)ob_get_clean();
}
```

Static files are embedded the same way: `include __DIR__ . '/../public/style.css'` inside `ob_start()` gives the
file's contents, compiled into the binary.

![A post with comments](../screenshots/blog-post.png)

### Security

- **Sessions**: a random token in an `HttpOnly`, `SameSite=Lax` cookie (`Secure` behind HTTPS), signed with the
  application key; the database keeps its SHA-256, the user and a CSRF token. Logging in issues a new token (no
  session fixation).
- **Application key** (`APP_KEY`, `./blog key:generate`): encrypts the 2FA secrets and signs the session cookie
  with `Phpn\Encrypter` ([Security](../server/security.md)). The container image (`APP_ENV=production`) refuses to
  start without it; in development a missing key is generated into `.env`. `APP_PREVIOUS_KEYS` and `./blog
  secrets:reencrypt` rotate it (examples/blog/README.md, *Key rotation*).
- **CSRF**: every `POST` outside the API needs the session's token (`_token` field or `X-CSRF-Token` header) —
  otherwise `419`. The comment form, open to visitors without a session, carries the token of a signed
  `HttpOnly`, `SameSite=Lax` visitor cookie instead (`Context::formToken()`): no session row per reader, and a
  forged or unsigned cookie is refused.
- **Rate limits** in the database, shared by all worker processes: comments (`COMMENT_LIMIT`) and failed logins.
- **Headers**: `Content-Security-Policy` (`'self'` only), `X-Frame-Options`, `nosniff`, `Referrer-Policy`.
- **Markdown** escapes raw HTML and allows only `http(s)`, `mailto` and relative link targets.
- **Uploads**: only JPEG, PNG, WebP and GIF, recognised by their first bytes (SVG, HTML and polyglots are refused);
  stored under random names in `UPLOAD_DIR`, served only by name from the `uploads` table with the stored type,
  `nosniff` and a sandboxing CSP. JPEG and PNG images also get 400 and 1200 pixel wide copies
  (phpn's [GD functions](../language/image.md)): upright from the EXIF orientation, without metadata, shown through
  `srcset` with their `width` and `height`.
- **Two-factor authentication**: the secret is stored encrypted (XChaCha20-Poly1305, bound to the user), TOTP codes cannot be replayed (the used time step is stored), recovery codes are
  SHA-256 hashes used once, the code step allows 5 tries per 5 minutes, and the password step rotates the session
  token. Turning 2FA off needs the password.

![The post editor with live preview](../screenshots/blog-admin.png)

### Cover images, drafts and scheduled posts

![The editor: cover image and publishing status](../screenshots/blog-editor-schedule.png)

- **Cover image**: the editor form is `multipart/form-data` with a *Cover image* field, checked, named and resized
  like the other images (migration `015_post_cover_image` adds `posts.cover`). Post pages show it in a `<figure>`
  with `srcset`, cards show the 400-pixel copy and `og:image` uses it. A replaced or removed cover is deleted unless
  the text still uses it; deleting a post deletes its cover.
- **Status**: *draft*, *scheduled* or *published* (`014_post_status_and_schedule` adds `status` and `publish_at`).
  A scheduled post needs a time in the future (UTC; the editor shows it in local time). There is no cron job: before
  each request one indexed query finds the posts that are due and publishes them, with `published_at` set to the
  scheduled time. Every public listing — home, the post's address, feeds, sitemap, search, tags, authors, the API,
  comments — keeps reading `published = 1`, so nothing unpublished leaks.
- **Preview**: authors and admins open an unpublished post at `/admin/posts/{id}/preview` — the real post page with
  a banner, `noindex` and no comments.

![A post with its cover image](../screenshots/blog-cover.png)

![A draft opened through its preview link](../screenshots/blog-draft-preview.png)

### Translations

![An Uzbek post with the language switcher](../screenshots/blog-uz-post.png)

- **Per-language posts**: `post_translations` (migration `019_translations_roles_activity_log`) holds a title,
  slug, text, excerpt and SEO fields per post and language. English has no prefix; the Uzbek pages are under `/uz`
  (home, posts, tags, search, `/uz/feed.xml`, `/uz/atom.xml`). An English slug under `/uz/posts/` redirects to the
  translation.
- **Search engines**: canonical links, `hreflang` alternates with `x-default`, `og:locale`, JSON-LD `inLanguage`
  and `translationOfWork`; sitemap entries per version with `xhtml:link` alternates; Atom entries link to the other
  versions.
- **Editor**: a tab per language (WAI-ARIA tabs) with a preview; a translation is *missing*, *outdated* (the SHA-256
  of the original's title and text changed since it was saved) or *translated*, also in the post list.

![The editor's language tabs: an outdated translation](../screenshots/blog-translation-tabs.png)

### Publishing calendar and time zone

![The publishing calendar](../screenshots/blog-calendar.png)

`/admin/calendar` (month or week) shows scheduled and published posts in the site's time zone (`/admin/settings`).
Scheduled posts move by drag and drop or Alt + arrow keys (a `fetch()` with the CSRF token in `X-CSRF-Token`, JSON
back, an `aria-live` message) or with their *Reschedule* form without JavaScript. `blog schedule:run` publishes due
posts from cron, each once, and the feeds and sitemap follow.

### Activity log and roles

![The activity log](../screenshots/blog-activity-log.png)

Every change in the admin, every login (failed ones too), the scheduler and the command line write to
`activity_log` with the user, IP address and browser. `/admin/activity` filters and pages it and exports CSV;
a retention setting and `blog activity:prune` keep it small. *Editors* (`user:create --role editor`) write and
schedule; settings, users and the activity log are for *admins*.

### Gallery

![A post with its gallery](../screenshots/blog-gallery.png)

Under the editor of a saved post, *Gallery* takes several pictures at once (`<input type="file" multiple
name="images[]">`, at most 10 a request and 60 a post). Each goes through the same code as the cover image and the
images of the text — `Uploads::store()`: the type from the bytes, 32 random hex digits as the name, 400 and 1200
pixel copies made upright and without metadata — so one bad file (an SVG, one over `UPLOAD_MAX_MB`) is refused with
its own message while the others are stored. Migration `017_post_gallery` adds `uploads.gallery_position` and
`uploads.alt`: gallery pictures are uploads of the post with a position, so deleting the post deletes them with
its other images. The editor lists them with an alt text field (the file name to start with), a position, arrows
and drag and drop to reorder (`admin.js` renumbers the positions; without JavaScript the numbers are typed) and
*Remove*; *Save the gallery* posts it all in one CSRF-protected form.

The post page shows a grid of the 400-pixel copies (`srcset`, `sizes`, `width`, `height`, `loading="lazy"`) whose
links point at the large copy, so without JavaScript a click opens the picture itself. `public/gallery.js` (about
100 lines, no library; loaded only by posts that have a gallery, from `'self'` as the CSP wants) turns the links
into a lightbox: a `<dialog>` opened with `showModal()` (focus stays inside, Escape closes it), the picture with its
alt text and *2 / 5*, previous / next buttons, the arrow keys and swipes, a click beside the picture to close, the
neighbours loaded ahead, and the focus back on the thumbnail when it closes.

![The lightbox](../screenshots/blog-lightbox.png)

### Bulk actions

![Several posts selected in the admin](../screenshots/blog-bulk.png)

Each row of the admin's post table has a checkbox that belongs to the bulk-action form above the table
(`form="bulk"`, so the per-row delete forms stay where they are). The form posts `ids[]`, the action — *Publish*,
*Unpublish* (back to draft, the first publication date kept), *Delete* (comments, images and gallery included) or
*Add a tag* — and the tag, to `POST /admin/posts/bulk`. That answer is a confirmation page listing the selected posts
with the same fields, `confirm=1` and the CSRF token; only the second post changes anything. Both steps are ordinary
forms checked against the session's CSRF token, so the feature works without JavaScript; with it, the bar counts the
selection, *select all* ticks the page and the tag field shows only for *Add a tag*. At most 200 posts at a time.

### Export and import

![The export / import page](../screenshots/blog-transfer.png)

*Admin*, *Export / import* (`/admin/transfer`). *Export* (a CSRF-protected `POST /admin/export`) downloads every
post as a ZIP archive:

```
manifest.json            {"format": "phpn-blog", "version": 1, "posts": [...], "images": [{"file", "bytes", "sha256"}]}
posts/<slug>.md          front matter, then the Markdown
images/<name>            the uploaded files (covers, gallery pictures, images of the text) under their stored names
```

```markdown
---
title: "Shipping a gallery"
slug: "shipping-a-gallery"
status: "scheduled"
published_at: null
publish_at: "2027-01-10 09:00:00"
tags: ["release", "php"]
cover: "images/3f0c….jpg"
gallery: [{"file": "images/91aa….png", "alt": "The lightbox"}]
---

The text…
```

Every front matter value is JSON, which is also YAML, so other tools read it; a hand-written `title: Hello` works
too. The blog's binary has no zlib, so `src/Zip.php` writes the archive with stored entries (images are compressed
already) and reads stored and deflated ones with a small inflater in plain PHP (after zlib's `puff.c`).

*Import* takes such an archive (`IMPORT_MAX_MB`, default 50) and is idempotent by slug: a post whose slug exists is
updated, any other one created; an image already stored for that post with the same bytes is used again, and one
whose name is taken by something else gets a new random name, with the text, the cover and the gallery following
it. Importing the same archive twice changes nothing. Everything is checked before anything is written, and any
problem refuses the whole archive with a list of messages:

- the archive: its size (413 above the limit), entries read from the central directory, every name a plain relative
  path — `../`, absolute paths, backslashes, drive letters, NUL and other control characters are refused (no zip
  slip; and names are only ever compared with the expected `manifest.json`, `posts/<slug>.md` and
  `images/<32 hex>.<ext>`, never used as paths), no other files, no duplicates, no encryption or ZIP64, at most
  10000 entries, each entry within its limit (manifest 4 MB, a post 1 MB, an image `UPLOAD_MAX_MB`) before it is
  read, a deflated entry never inflated past its declared size (a zip bomb stops there) and every CRC-32 checked;
- the manifest's format and version, each post's title, slug (the file name), status, times, tags, text, and its
  images: present in the archive and a real JPEG, PNG, WebP or GIF of their extension (`Uploads::inspect()`).

### Statistics

`/admin/stats` shows posts per status, comments waiting for approval and approved, the comments of the last 30 days
as a bar chart, the most-read posts and the scheduled posts. The chart is an SVG drawn on the server
(`src/Stats.php`: one `<rect>` per day with a `<title>`, colours from `style.css` since the CSP allows no inline
styles) followed by a table of the same numbers; the page loads no chart library.

Views (`016_post_views`, `posts.views`) count plain `GET`s of published posts by visitors who are not signed in,
not prefetching and not bots or command-line clients, once per reader per post per 30 minutes. They are summed in
memory and written every `VIEW_FLUSH_SECONDS` (default 10), one `UPDATE` per post.

![The statistics page](../screenshots/blog-stats.png)

### Comments and moderation

![A post with comments](../screenshots/blog-comments.png)

A comment has a name, an optional e-mail address (never shown) and plain text. `Comments::render()` escapes all of
it, keeps paragraphs and line breaks and turns `http(s)://` addresses into links with `rel="nofollow ugc noopener"`;
Markdown and HTML stay text, and `javascript:` is never a link. Spam has four hurdles: the CSRF token above, a
hidden `website` field that only bots fill in (their comment is dropped quietly), the rate limit per client
(`COMMENT_LIMIT`, counted only for valid comments, not for signed-in admins) and moderation.

New comments go through `Moderation::decide()`. *Admin*, *Comments*, *Settings* (`/admin/comments/settings`)
chooses the mode — stored in the `settings` table (migration `018_moderation_and_notifications`), the first default
from `COMMENT_MODERATION` (`1`: hold all, `0`: off):

| Mode | A visitor's comment waits when |
|---|---|
| Hold all | always |
| Hold first-time commenters | the e-mail address (any letter case) has no approved comment yet, or there is none |
| Hold if links > N | it has more than N `http(s)://` or `www.` addresses (N from 0 to 50) |
| Off | never |

The same page holds a word blocklist (one word or phrase per line, up to 500; repeats are dropped, any letter case).
A comment whose text, name or e-mail contains one as a whole word goes straight to spam, whatever the mode, and
nobody is e-mailed; the visitor sees the same *will appear once approved* answer as for a held comment. An admin's
own comments never wait. The queue (`/admin/comments`) has three tabs — waiting, approved, spam — and shows why a
comment waits (*held: first comment from this address*, *held: too many links*, *spam: a blocked word*). Each
comment can be approved, rejected (deleted), marked as spam or back; tick several and choose *Approve*, *Reject*
or *Mark as spam* from the bulk bar: like the posts' bulk actions (the same template, script and CSRF check), it
lists them and asks again first. The admin header shows *Comments* with the number waiting as a badge.

![The moderation queue](../screenshots/blog-moderation-queue.png)

![Moderation settings](../screenshots/blog-moderation-settings.png)

### E-mail

![A notification e-mail](../screenshots/blog-notification-email.png)

`Mailer` sends through `MAIL_DRIVER`: `log` writes each message as an `.eml` file to `MAIL_DIR` (default
`storage/mail`; open it in any mail program), `smtp` sends it with [`Phpn\Mail`](../server/mail.md)'s SMTP client
(`MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION=tls` for STARTTLS or `ssl`, `MAIL_USERNAME`, `MAIL_PASSWORD`,
`MAIL_FROM`; the certificate is verified, `PHPN_CA_FILE` names another CA file). `./blog mail:test you@example.com`
sends a test message. With `MAIL_QUEUE=database` a request only stores the message in `mail_queue` and
`./blog queue:work` (a second process; `--once` for cron) delivers it, retrying a failure up to five times with a
growing pause; without it the message goes out during the request. A mail error is logged and never loses the
comment.

`Notifier` decides who is told: the post's author about every new comment (with the moderation link when it waits),
every other admin about held comments, and a commenter who ticked *E-mail me when my comment is approved* once it
is approved (in the language they wrote in). Every message has a text and an HTML part. Admins switch each kind off
at `/admin/notifications`. Every e-mail carries an unsubscribe link — `/unsubscribe?token=` with the kind and the
address signed by `APP_KEY` (`Encrypter::sign()`), so it cannot be forged or turned into another kind — and the
`List-Unsubscribe` / `List-Unsubscribe-Post` headers for the mail program's one-click button (RFC 8058, a POST
without a CSRF token). The page asks before it records the address in `mail_unsubscribes`.

![Notification settings](../screenshots/blog-notification-preferences.png)

### Feeds

![A tag's feed in the browser](../screenshots/blog-tag-feed.png)

`/feed.xml` (RSS 2.0) and `/atom.xml` (Atom 1.0) carry the 20 newest published posts with their full HTML,
excerpt (Atom `summary`), author, tags and dates, and the layout announces both with `<link rel="alternate">`.
Links are absolute — `APP_URL`, otherwise the request's host — including the `/uploads/...` images and
`/posts/...` links inside the post HTML. Every text goes through `Feed::escape()`: XML-escaped, and characters
XML 1.0 forbids (control characters) removed, so a post title such as `<b>"&"</b> ]]>` cannot break the feed.
Atom entries have a `tag:` URI as their id, which stays the same when a post's URL name changes, and `updated`
from the post's last edit; the feed's `updated`, RSS `lastBuildDate` and the `Last-Modified` header are the newest
edit.

The feeds (also each tag's and author's) and the sitemap are cached per worker process (`HttpCache`) with an
`ETag` (a hash of the document) and `Last-Modified`, and `Cache-Control: public, no-cache`: a reader that sends
`If-None-Match` (which wins) or `If-Modified-Since` gets `304` without a body. Every change to a post, a tag, a
cover or an author profile writes a new content version to `settings`, so the next request makes the documents
again; after a deletion `Last-Modified` is the time of the deletion, so it never goes back.

![sitemap.xml in the browser](../screenshots/blog-sitemap.png)

### Authors and tags

Every user has a public page, `/authors/{slug}` (migration `012_author_profiles` adds `slug`, `bio`, `links`,
`avatar` to `users` and gives existing users a unique slug from their name): the display name, the bio rendered by
the same Markdown renderer as posts (raw HTML stays text, only `http(s)`, `mailto` and relative links), up to five
links (`rel="me nofollow noopener"`), the avatar and the author's published posts, five a page. *Admin*, *Profile*
(`/admin/profile`, a multipart form) edits the signed-in user's own profile. An avatar goes through the same byte
checks as post images; `Uploads::storeAvatar()` then cuts a square from the middle with `imagecopyresampled()`,
turns it upright from the EXIF orientation and writes 64 and 256 pixel copies without metadata (PNG keeps its
transparency, everything else becomes JPEG). The uploaded file itself is not kept; a new avatar or *Remove the
avatar* deletes the old copies. Post pages and post cards link the author's name.

![An author page](../screenshots/blog-author.png)

`/tags` lists every tag that has published posts, by name, with the number of posts (the most used set larger);
`/tags/{slug}` is paginated and has its own RSS feed, `/tag/{slug}/feed.xml` (`/tags/{slug}/feed.xml` answers too),
announced in the page's head; it has the tag's published posts only, and a tag of drafts has no feed (404). Each
author has one as well, `/authors/{slug}/feed.xml`, announced on the author page. Tags are
edited as a comma-separated list in the post editor. A tag is found by its name in any letter case (`PHP` and `php`
are one tag) and gets its slug once, when it is created: names that make the same slug get `-2`, `-3`... (`C` is
`/tags/c`, `C++` is `/tags/c-2`), and a slug never changes while the tag exists.

![The tag index](../screenshots/blog-tags.png)

### Search engines and link previews

- **`/sitemap.xml`** (sitemaps.org 0.9): the home page, `/tags`, every tag page, every author with published posts
  and every published post, each with `<lastmod>` (a post's last edit; a tag's or author's newest post; the home
  page's newest post), `ETag`, `Last-Modified` and `304`. Above `Sitemap::MAX_URLS` (50,000, the protocol's limit) addresses it becomes a
  `<sitemapindex>` of `/sitemap-1.xml`, `/sitemap-2.xml`, ... in a stable order (new posts only change the last part).
- **`/robots.txt`**: `Disallow: /admin` and `/login`, and `Sitemap:` with the absolute URL.
- **In every page's head** (`templates/layout.php`, from the `seo` data a page passes to `View::page()`): the
  description (a post's excerpt, an author's bio), `<link rel="canonical">` (without `?lang=`, with `?page=` after
  page 1), Open Graph (`og:type` article / profile / website, `og:image` with its size, `article:published_time`,
  `article:author`, `article:tag`) and a Twitter card. A post's picture is the largest copy of its first uploaded
  image, an author's their avatar; otherwise `/og-image.png`, a 1200 x 630 PNG the binary draws with the image
  functions. Everything is escaped with `htmlspecialchars()`.
- **JSON-LD**: `BlogPosting` on posts (headline, description, dates, author with URL, image, keywords, publisher),
  `Person` on author pages (name, URL, description, image, `sameAs` links), `Blog` on the home page. `View::jsonLd()`
  encodes with `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`, so a title such as `</script>` cannot
  end the script element.
- **`noindex`** (`<meta name="robots" content="noindex, nofollow">`) on the admin, the login, search results, error
  pages and drafts.
- **Slug changes**: when a post's URL name changes (editor or API), the old one is kept in `post_slugs` (migration
  `013_post_slug_history`) and `/posts/<old>` answers `301` with the current address, the query string kept — no
  chains, since every old slug points at the post. A new post may take an old address; it then wins.

![The head of a post page](../screenshots/blog-seo-head.png)

### Search

Migration `005_posts_full_text_search` creates an FTS5 index (`posts_fts`, external content, kept in sync with
every insert, update and delete by triggers) when the SQLite library has FTS5 — the SQLite phpn links has it;
`./blog migrate` says which one it uses and `/api/health` reports `"search": "fts5"` or `"like"`. Queries are split
into words, each quoted (no FTS syntax from visitors) and prefix-matched (`"compil"*`), and ranked with `bm25()`
weighting the title five times the body. Without FTS5, or on PostgreSQL, every word must appear in the title or body
(`LIKE` / `ILIKE`).

`Search::highlight()` and `Search::snippet()` mark the result, the same way for every backend: the text is escaped
first, then each word that starts with a searched word is wrapped in `<mark>` (*compil* marks *compiler*), in the
title, the tags and a ~240-character snippet of the post's text around the first match. Results are paginated, the
pager keeps `?q=`, and the header of every page has a search box.

![Search results with the words marked](../screenshots/blog-search.png)

## Tests

```bash
php tests/blog.php                                    # SQLite
php tests/blog.php --pgsql postgres://phpn:phpn@127.0.0.1:5432/phpn_test
```

The script builds the binary, migrates and seeds a temporary database, starts the server (two workers) on a free
port and checks about 540 things over HTTP: pages, pagination, search (marked snippets, the index following every
change, the `LIKE` fallback), comments (CSRF, validation, rate limits, every moderation mode, the blocklist, bulk approve / reject / spam),
e-mail (the `.eml` files, approval and held-comment messages, preferences, signed unsubscribe links, SMTP with STARTTLS
and AUTH against a fake server in `tests/blog-fake-smtp.php`, the queue and its retries), HTTP caching (ETag, 304,
new documents after a change), both
feeds (well-formed XML checked with `DOMDocument`, escaping, the 20-post limit, updated dates), the sitemap
(validated with `DOMDocument::schemaValidateSource()`, the index above 50,000 addresses), meta tags and JSON-LD of
hostile titles (parsed back with `DOMDocument` and `json_decode()`), slug redirects, tags, author pages, avatars,
login and CSRF rejection, creating/editing/deleting posts, image uploads (malicious files included), autosave,
the tag and author feeds (drafts, scheduled and unpublished posts left out), the gallery (several files, refused
ones, order, alt texts escaped, deletion with the post, the lightbox script), export and import (round trip,
idempotence, renamed images, deflated archives from libzip, zip-slip names, oversized archives and entries, zip
bombs, damaged entries, bad front matter, CSRF), bulk actions (the confirmation step, CSRF, each action),
translations (the `/uz` pages, hreflang, feeds, sitemap alternates, search per language, the editor's states), the
calendar (drag and drop with CSRF, the form, the time zone), `schedule:run`, the activity log (filters, CSV, pruning)
and roles,
two-factor authentication (RFC 6238 test vectors, recovery codes, replay, rate limits), the API with and without a
token and the health check. CI runs it on every push.

## Deploy

### Container image

`examples/blog/Dockerfile` builds the binary in a `debian:bookworm-slim` stage and runs it on
`gcr.io/distroless/base-debian12` (glibc, OpenSSL, CA certificates; no shell) with only the shared libraries `ldd`
lists for it: about 55 MB on disk, 15 MB compressed. The blog runs as uid 65532; the container starts as root only
so that its `blog` command (`examples/blog/docker/entrypoint.c`) can hand a root-owned volume to that user before it
drops root. The SQLite database lives on the `/data` volume and `blog serve --migrate` migrates it on start.

```bash
# from a phpn checkout (phpn from the checkout; `docker build -t phpn-blog .` in examples/blog fetches it from GitHub)
docker build --build-context phpn=. -t phpn-blog examples/blog
docker volume create blog-data
key=$(docker run --rm phpn-blog key:generate --show)   # APP_KEY: keep it with your secrets
docker run --rm -v blog-data:/data phpn-blog migrate
docker run --rm -v blog-data:/data -e ADMIN_PASSWORD=choose-a-long-one phpn-blog seed
docker run -d --name blog -p 8080:8080 -v blog-data:/data -e APP_KEY="$key" -e API_TOKEN=$(openssl rand -hex 32) phpn-blog
curl localhost:8080/api/health
```

`tests/blog-docker.sh --build` builds the image and checks it against a real Docker engine: `migrate` and `seed` on
a volume, `/`, a post page, `/api/health`, `/feed.xml`, `/atom.xml`, `/sitemap.xml`, `/robots.txt`, an author page,
`/og-image.png` and an API write from the host, non-root processes, the
Docker health check, `docker exec`, data surviving `docker restart` and a new container, a clean exit on SIGTERM and a
fresh root-owned volume, and that the server refuses to start without `APP_KEY`. CI runs it on every push (the `blog-docker` job of `.github/workflows/ci.yml`).

### Fly.io

`examples/blog/fly.toml` configures Fly.io (region `fra`, the `blog_data` volume for SQLite, health check on
`/api/health`). Two ways to deploy:

- **GitHub Actions**: `.github/workflows/blog-deploy.yml` (run it from the Actions tab, or push a `blog-v*` tag)
  builds the image from the same commit and runs `tests/blog-docker.sh` on it. When the repository has a
  `FLY_API_TOKEN` secret it then creates the app and the volume if needed, pushes that image to `registry.fly.io`
  and runs `flyctl deploy --image ... --ha=false`; without the secret it only builds and checks. Optional:
  the `BLOG_API_TOKEN` and `BLOG_APP_KEY` secrets (the app's `API_TOKEN` and `APP_KEY`; an app without `APP_KEY`
  gets a generated one) and the `BLOG_FLY_APP`, `BLOG_FLY_ORG`, `BLOG_APP_URL`
  variables.
- **By hand**: `fly launch --no-deploy --copy-config`, `fly volumes create blog_data`, `fly secrets set
  APP_KEY=base64:$(openssl rand -base64 32) API_TOKEN=...`, `fly deploy --ha=false`, then `fly ssh console -C "blog seed"`.

The exact commands are in the
[README](https://github.com/abbosjon-dev/phpn/tree/main/examples/blog#deploy-to-flyio). See also
[Server deploy](../deploy/server.md).
