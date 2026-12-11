# Tutorial: a blog with a reader app

Build a blog with server-rendered HTML pages — Markdown posts, tags, comments, an admin area, pagination and an RSS
feed — and a native reader app (desktop, Android, web) that reads the same posts through a JSON API. Everything is
PHP, compiled by phpn into one server binary and one app.

!!! tip "New to phpn?"

    [Your first blog](first-blog.md) starts smaller: `phpn new blog myblog` makes a blog server in one native
    binary, and the tutorial goes from install to a Docker image.

![The blog in a browser](../screenshots/tutorial-blog-web.png)

## 1. Create the project

```bash
phpn new myblog --template blog-reader
cd myblog
phpn migrate --seed        # blog.db: a welcome post, 11 demo posts, tags, comments, one draft
phpn run server.php        # http://localhost:8080
```

`phpn new --list` shows every template. The project has the usual layout ([Project structure](../project.md)):

```
myblog/
├── server.php                  the server: database, CORS, health check
├── routes/web.php              pages, admin, RSS
├── routes/api.php              JSON for the app (under /api)
├── config/app.php, .env.example  settings (copy to .env; phpn new put an APP_KEY there)
├── main.php                    the reader app
├── app/Models/                 Post, Tag, Comment
├── app/Controllers/            BlogController, AdminController, FeedController, ApiController
├── app/Support/Markdown.php    Markdown → HTML (server) and → blocks (app)
├── app/Http/Middleware/        AdminAuth: the admin password
├── views/web/                  HTML templates (Layout, Index, Post, admin/Posts, admin/Form)
├── views/pages/, components/   the app's screens
├── database/                   migration, factories, seeder
└── tests/                      MarkdownTest, BlogTest, ApiTest, AppTest
```

## 2. The data: posts, tags, comments

One migration creates the tables (`database/migrations/…_create_blog_tables.php`). Tags are many-to-many through
`post_tag`; comments belong to a post and go when it is deleted:

```php
Schema::create('post_tag', function (Blueprint $t) {
    $t->foreignId('post_id')->constrained()->cascadeOnDelete();
    $t->foreignId('tag_id')->constrained()->cascadeOnDelete();
    $t->primary(['post_id', 'tag_id']);
});
```

The model declares the relations and the rules (`app/Models/Post.php`):

```php
class Post extends Model
{
    const RULES = ['title' => 'required|string|max:200', 'body' => 'required|string', 'slug' => 'required|max:220'];
    const FILLABLE = ['title', 'body', 'published'];

    public string $title = '';
    public string $slug = '';
    public string $body = '';
    public bool $published = false;
    public ?int $published_at = null;

    public function tags(): ModelQuery
    {
        return $this->belongsToMany(Tag::class)->orderBy('name');
    }

    public function comments(): ModelQuery
    {
        return $this->hasMany(Comment::class)->oldest();
    }

    public function scopeLive(ModelQuery $q): void       // local scope: Post::live(), $tag->posts()->live()
    {
        $q->where('published', true)->latest('published_at');
    }
}
```

`$post->syncTags('php, Native apps')` creates missing tags and calls `$post->tags()->sync([...])`. See
[Database](../server/database.md#many-to-many) for the relation API.

## 3. Markdown

There is no Markdown library to install: `app/Support/Markdown.php` is a small renderer in plain PHP (headings,
paragraphs, `**bold**`, `*italic*`, `` `code` ``, links, images, lists, quotes, code blocks, rules). It escapes raw
HTML and only allows `http(s)`, `mailto` and relative link targets, so comments and posts cannot inject scripts.

```php
Markdown::toHtml("# Hello\n\nSome **bold** text");   // <h1>Hello</h1>\n<p>Some <strong>bold</strong> text</p>
Markdown::blocks($post->body);                       // [['type' => 'heading', 'level' => 1, 'text' => 'Hello'], ...]
Markdown::excerpt($post->body, 160);                 // the first paragraph as plain text
```

The server uses `toHtml()`; the app draws `blocks()` with widgets. `tests/MarkdownTest.php` pins the output.

## 4. Pages and pagination

`routes/web.php` maps URLs to controllers:

```php
Route::get('/', [BlogController::class, 'index'])->name('home');
Route::get('/posts/{slug}', [BlogController::class, 'show'])->name('posts.show');
Route::post('/posts/{slug}/comments', [BlogController::class, 'comment'])->name('posts.comment');
Route::get('/tags/{slug}', [BlogController::class, 'tag'])->name('tags.show');
Route::get('/feed.xml', [FeedController::class, 'rss'])->name('feed');
```

`index()` hands a [`Paginator`](../server/pagination.md) to the template — five posts per page, their tags
loaded with one extra query (`with('tags')`) and their comment counts in the same query (`withCount('comments')`).
Without a page argument, `paginate()` reads `?page=` from the request and builds the pager links:

```php
public function index(): Response
{
    return view('web/Index', [
        'title' => 'My blog', 'heading' => '',
        'posts' => Post::live()->with('tags')->withCount('comments')->paginate(perPage: Post::PER_PAGE),
    ]);
}
```

```smarty
{foreach $posts as $post}
  <article>
    <h2><a href="/posts/{$post->slug}">{$post->title}</a></h2>
    <div class="meta">{$post->date()|date_format:'M j, Y'} · {$post->comments_count|plural:'comment':'comments'}
      {foreach $post->tags as $tag} <a class="tag" href="/tags/{$tag->slug}">#{$tag->name}</a>{/foreach}
    </div>
    <p>{$post->excerpt()}</p>
  </article>
{/foreach}
<div class="pager">
  {$posts->links('← Newer', 'Older →') nofilter}
  <span class="meta">Page {$posts->page} of {$posts->lastPage}</span>
</div>
```

The post page prints the rendered Markdown unescaped — `{$post->html() nofilter}` — because the renderer already
escaped it. Every other `{$…}` is HTML-escaped automatically.

![A post with comments](../screenshots/tutorial-blog-post-web.png)

## 5. Comments: a form with validation

The comment form is a plain HTML `<form method="post">`. The controller creates the comment through the relation;
`Comment::RULES` are checked on create, and a failure throws an `HttpError` with a message per field. Instead of
the JSON 422 an API would answer, the page is shown again with the errors and what the visitor typed:

```php
public function comment(string $slug, Request $r): ?Response
{
    $post = Post::bySlug($slug);
    if ($post === null) {
        return null;                                   // 404
    }
    $input = ['author' => trim((string)$r->input('author', '')), 'body' => trim((string)$r->input('body', ''))];
    try {
        $post->comments()->create(Comment::fillable($input));
    } catch (HttpError $e) {
        return $this->page($post, $input, $e->errors(), 422);
    }
    return Response::redirect("/posts/{$post->slug}#comments");
}
```

## 6. The admin area

`/admin` lists every post, drafts included, with forms to create, edit and delete. HTML forms only send `GET` and
`POST`, so updating is `POST /admin/posts/{post}` and deleting `POST /admin/posts/{post}/delete` (with a
`confirm()` in the browser). `{post}` is [route model binding](../server/server.md#route-model-binding): a missing
post is a 404 before the controller runs.

```php
Route::prefix('/admin')->middleware(AdminAuth::class)->name('admin.')->group(function () {
    Route::get('', [AdminController::class, 'index'])->name('index');
    Route::get('/posts/new', [AdminController::class, 'create'])->name('posts.create');
    Route::post('/posts', [AdminController::class, 'store'])->name('posts.store');
    Route::get('/posts/{post}/edit', [AdminController::class, 'edit'])->name('posts.edit');
    Route::post('/posts/{post}', [AdminController::class, 'update'])->name('posts.update');
    Route::post('/posts/{post}/delete', [AdminController::class, 'destroy'])->name('posts.destroy');
});
```

`AdminAuth` (`app/Http/Middleware/AdminAuth.php`) is a [middleware](../server/routing.md#middleware) that asks for HTTP Basic credentials — the user
`ADMIN_USER` and password `ADMIN_PASSWORD` (default `admin` / `secret`; set your own before going online):

```bash
ADMIN_PASSWORD='long and secret' phpn run server.php   # or ADMIN_PASSWORD=... in .env
```

![Editing a post](../screenshots/tutorial-blog-admin.png)

## 7. RSS

`FeedController::rss()` builds RSS 2.0 by hand: the 20 newest posts, each with its link and the rendered HTML as the
description. Links are absolute: `APP_URL`, otherwise the request's `Host` header.

```bash
curl localhost:8080/feed.xml
```

## 8. The JSON API and the reader app

The same models serve JSON for the app (`ApiController`):

```bash
curl 'localhost:8080/api/posts?page=2'        # {"data": [{"title", "slug", "excerpt", "date", "tags"}], "page": 2, ...}
curl localhost:8080/api/posts/welcome         # the post: body (Markdown), html, comments
curl -d '{"author": "Ann", "body": "Nice!"}' localhost:8080/api/posts/welcome/comments
```

The app (`main.php`) keeps its state in `app/Stores/BlogStore.php`. Requests run with
[`http()->async()`](../network/http.md#async-requests), so the screen never freezes, and `cache: true` keeps the last
answer for offline use:

```php
public function more(): void
{
    $this->loading = true;
    http($this->server)->async()->get('/api/posts', ['page' => $this->page + 1], cache: true)
        ->then(function (array $d) {
            $this->posts = array_merge($this->posts, $d['data']);
            $this->page = $d['page'];
            $this->lastPage = $d['lastPage'];
        })
        ->catch(fn (FetchError $e) => $this->error = self::message($e))
        ->finally(fn () => $this->loading = false);
}
```

The post page draws the Markdown blocks with widgets (`views/components/Prose.tpl`) — the same `Markdown` class
the server uses is compiled into the app:

```smarty
{foreach $blocks as $b}
    {if $b.type == 'heading'}
        {title size=($b.level == 1 ? 24 : 20)}{Markdown::plain($b.text)}{/title}
    {elseif $b.type == 'list'}
        {foreach $b.items as $item}
            {row gap=8}{text color=primary bold}•{/text}{text wrap grow}{Markdown::plain($item)}{/text}{/row}
        {/foreach}
    {else}
        {text wrap}{Markdown::plain($b.text)}{/text}
    {/if}
{/foreach}
```

| Post list | A post |
|---|---|
| ![Reader app: posts](../screenshots/tutorial-blog-app.png) | ![Reader app: a post](../screenshots/tutorial-blog-app-post.png) |

```bash
phpn run                                         # desktop (reads http://127.0.0.1:8080, or BLOG_SERVER)
phpn build --target web main.php -o dist/index.html   # browser (CORS is on in server.php)
phpn apk main.php                                # Android — set the server address with the gear icon
```

## 9. Tests

```bash
phpn test
```

`tests/BlogTest.php` requires `server.php` (it does not listen under `phpn test`) and calls it in-process with a fresh
database. Factories make the posts; `form()` posts URL-encoded fields like a browser:

```php
test('admin: create, validate, edit and delete a post', function () {
    $bad = form('/admin/posts', ['title' => '', 'body' => ''], ADMIN);
    expect($bad)->toHaveStatus(422);
    expect($bad->body)->toContain('title is required');

    $r = form('/admin/posts', ['title' => 'Release notes!', 'body' => '# v1', 'tags' => 'news, php', 'published' => '1'], ADMIN);
    expect($r)->toHaveStatus(302);
    expect(get('/posts/release-notes')->body)->toContain('<h1>v1</h1>');
});
```

`tests/AppTest.php` starts the app headlessly ([UI script](../tools/testing.md#ui-script)) without a server and
checks that it reports the unreachable server instead of crashing.

## 10. Ship it

```bash
phpn build server.php            # ./myblog-server — one native binary, no PHP needed on the server
PORT=80 ADMIN_PASSWORD=… ./myblog-server
```

Ideas to continue: an `excerpt` field, comment moderation (a `approved` column checked in `Post::comments()`), or a
search box (`Post::live()->search('title', $q)`).

## 11. Images, autosave and two-factor authentication

The example app in [`examples/blog`](../examples/blog.md) (plain PHP, no framework) goes further than this
template; its code is a good place to copy from.

**Image uploads.** The server hands you the raw body, so `src/Multipart.php` splits multipart/form-data into fields
and files. Never trust the file name or the browser's Content-Type; decide the type from the bytes and make the
name yourself:

```php
$info = match (true) {
    str_starts_with($data, "\x89PNG\r\n\x1a\n") => self::png($data),       // width/height from IHDR
    str_starts_with($data, "\xFF\xD8\xFF") => self::jpeg($data),            // ... from the SOF marker
    str_starts_with($data, 'GIF87a'), str_starts_with($data, 'GIF89a') => self::gif($data),
    str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP' => self::webp($data),
    default => null,                                                        // SVG, HTML, scripts ...
};
$name = bin2hex(random_bytes(16)) . '.' . $ext;                             // never the uploaded name
```

`GET /uploads/{name}` answers only names that match `^[a-f0-9]{32}\.(jpg|png|webp|gif)$` (or a resized copy
`<name>-400.jpg` listed in the row's `variants`) and are in the `uploads` table, with the stored type,
`Cache-Control: public, max-age=31536000, immutable` and `X-Content-Type-Options: nosniff`.

JPEG and PNG uploads also get resized copies, made with the same GD functions as in PHP (phpn has them built in, see
[Images](../language/image.md)):

```php
$img = @imagecreatefromstring($data);                                         // false: keep the original only
$img = self::upright($img, self::orientation($path));                         // EXIF Orientation: imagerotate/imageflip
foreach ([400, 1200] as $vw) {
    if ($vw < imagesx($img)) {
        imagejpeg(imagescale($img, $vw), $this->path(self::variantName($name, $vw)), 82);   // no EXIF in the copy
    }
}
```

The post page then gets `<img src="/uploads/<name>-1200.jpg" srcset="... 400w, ... 1200w" sizes="..." width height>`
(`Uploads::responsive()`).

![The editor with an uploaded image](../screenshots/blog-editor-image.png)

**Autosave.** A few lines of JavaScript post the editor's fields to `POST /admin/drafts` every 5 seconds and when a
field loses focus, with the CSRF token in the `X-CSRF-Token` header, and show *Draft saved at 14:03*. The restore
prompt is rendered by the server (a link and a form), so without JavaScript the editor still works exactly as
before.

**Two-factor authentication.** TOTP is a few lines on top of `hash_hmac()` (RFC 4226 truncation, RFC 6238 time
steps):

```php
$hmac = hash_hmac('sha1', pack('NN', $counter >> 32, $counter & 0xFFFFFFFF), $key, true);
$offset = ord($hmac[19]) & 0x0F;
$value = ((ord($hmac[$offset]) & 0x7F) << 24) | (ord($hmac[$offset + 1]) << 16)
    | (ord($hmac[$offset + 2]) << 8) | ord($hmac[$offset + 3]);
$code = str_pad((string)($value % 1000000), 6, '0', STR_PAD_LEFT);
```

Enrolment shows the `otpauth://totp/...` URI as a QR code that `src/QrCode.php` draws as SVG (byte mode, error
correction M, all 40 versions), then asks for the first code before storing the secret. The login asks for a code
after the password; used time steps are stored so a code cannot be replayed, ten recovery codes are kept as
SHA-256 hashes and work once, and wrong codes are rate limited. `tests/blog.php` checks the implementation against
the RFC 6238 test vectors.

| Set-up | The login step |
|---|---|
| ![2FA set-up with a QR code](../screenshots/blog-2fa-setup.png) | ![The code step of the login](../screenshots/blog-2fa-login.png) |
