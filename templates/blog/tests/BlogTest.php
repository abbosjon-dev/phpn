<?php
// phpn test — the blog's pages, login and editor, through App::handle() on an in-memory database (no network)

use App\Config;
use App\Database;
use App\Http\App;
use App\Migrator;
use App\Posts;
use App\Users;
use Phpn\AppKey;
use Phpn\Encrypter;
use Phpn\Http\Request;
use Phpn\Http\Response;

/** a fresh app: migrated in-memory database, one admin */
function blog(): App
{
    $db = new Database(':memory:');
    (new Migrator($db))->migrate();
    (new Users($db))->save('admin@example.com', 'Admin', 'secret-password');
    return new App(new Config(title: 'Test blog'), $db, new Encrypter(AppKey::generate()));
}

/** the "name=value" of a response's Set-Cookie header */
function cookieOf(Response $r): string
{
    $set = (array)($r->headers['Set-Cookie'] ?? []);
    return explode(';', (string)($set[0] ?? ''))[0];
}

/** logs in; returns [cookie, CSRF token] */
function login(App $app): array
{
    $form = $app->handle(new Request('GET', '/login'));
    preg_match('/name="_token" value="([0-9a-f]+)"/', $form->body, $m);
    $r = $app->handle(new Request('POST', '/login', [], ['cookie' => cookieOf($form), 'content-type' => 'application/x-www-form-urlencoded'],
        http_build_query(['_token' => $m[1], 'email' => 'admin@example.com', 'password' => 'secret-password'])));
    expect($r->status)->toBe(303);
    $cookie = cookieOf($r);
    $admin = $app->handle(new Request('GET', '/admin', [], ['cookie' => $cookie]));
    preg_match('/name="_token" value="([0-9a-f]+)"/', $admin->body, $m);
    return [$cookie, $m[1]];
}

test('home page and a missing post', function () {
    $app = blog();
    $home = $app->handle(new Request('GET', '/'));
    expect($home->status)->toBe(200);
    expect($home->body)->toContain('Test blog');
    expect($app->handle(new Request('GET', '/posts/nope'))->status)->toBe(404);
});

test('the admin needs a login', function () {
    $app = blog();
    expect($app->handle(new Request('GET', '/admin'))->headers['Location'] ?? '')->toBe('/login');
    expect($app->handle(new Request('POST', '/admin/posts', [], [], 'title=x&body=y'))->status)->toBe(401);
});

test('log in, write a post, see it on the home page', function () {
    $app = blog();
    [$cookie, $token] = login($app);
    $headers = ['cookie' => $cookie, 'content-type' => 'application/x-www-form-urlencoded'];
    $r = $app->handle(new Request('POST', '/admin/posts', [], $headers,
        http_build_query(['_token' => $token, 'title' => 'First steps', 'body' => 'Hello from a test.', 'published' => '1'])));
    expect($r->status)->toBe(303);
    expect($app->handle(new Request('GET', '/'))->body)->toContain('First steps');
    expect($app->handle(new Request('GET', '/posts/first-steps'))->body)->toContain('Hello from a test.');

    $bad = $app->handle(new Request('POST', '/admin/posts', [], $headers, http_build_query(['_token' => $token, 'title' => '', 'body' => ''])));
    expect($bad->status)->toBe(422);
    expect($bad->body)->toContain('aria-invalid="true"');

    $missing = $app->handle(new Request('POST', '/admin/posts', [], $headers, 'title=No+token&body=x'));
    expect($missing->status)->toBe(419);
});

test('slugs come from the title', function () {
    expect(Posts::slugify('Hello, World!'))->toBe('hello-world');
    expect(Posts::slugify('O‘zbekiston'))->toBe('ozbekiston');
});

test('sitemap, robots.txt and the meta tags of a post', function () {
    $app = blog();
    [$cookie, $token] = login($app);
    $app->handle(new Request('POST', '/admin/posts', [], ['cookie' => $cookie, 'content-type' => 'application/x-www-form-urlencoded'],
        http_build_query(['_token' => $token, 'title' => 'Tom & "Jerry" <b>', 'body' => 'A <i>short</i> story.', 'published' => '1'])));

    $sitemap = $app->handle(new Request('GET', '/sitemap.xml', [], ['host' => 'blog.test']));
    expect($sitemap->headers['Content-Type'] ?? '')->toBe('application/xml; charset=utf-8');
    expect($sitemap->body)->toContain('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">');
    expect($sitemap->body)->toContain('<url><loc>http://blog.test/posts/tom-jerry-b</loc><lastmod>');
    $robots = $app->handle(new Request('GET', '/robots.txt', [], ['host' => 'blog.test']))->body;
    expect($robots)->toContain("Disallow: /admin\n");
    expect($robots)->toContain('Sitemap: http://blog.test/sitemap.xml');

    $page = $app->handle(new Request('GET', '/posts/tom-jerry-b', [], ['host' => 'blog.test']))->body;
    expect($page)->toContain('<link rel="canonical" href="http://blog.test/posts/tom-jerry-b">');
    expect($page)->toContain('<meta property="og:title" content="Tom &amp; &quot;Jerry&quot; &lt;b&gt;">');
    expect($page)->toContain('<meta name="description" content="A &lt;i&gt;short&lt;/i&gt; story.">');
    expect($page)->not()->toContain('noindex');
    expect($app->handle(new Request('GET', '/login'))->body)->toContain('<meta name="robots" content="noindex, nofollow">');
});

test('drafts and scheduled posts stay hidden until their time; views and statistics', function () {
    $app = blog();
    [$cookie, $token] = login($app);
    $headers = ['cookie' => $cookie, 'content-type' => 'application/x-www-form-urlencoded'];
    $later = gmdate('Y-m-d\TH:i', time() + 3600);
    $r = $app->handle(new Request('POST', '/admin/posts', [], $headers,
        http_build_query(['_token' => $token, 'title' => 'Next week', 'body' => 'Not yet.', 'status' => 'scheduled', 'publish_at' => $later])));
    expect($r->status)->toBe(303);
    expect($app->handle(new Request('GET', '/posts/next-week'))->status)->toBe(404);
    expect($app->handle(new Request('GET', '/feed.xml'))->body)->not()->toContain('next-week');
    $id = (int)$app->db->value("SELECT id FROM posts WHERE slug = 'next-week'");
    expect($app->handle(new Request('GET', "/admin/posts/$id/preview", [], ['cookie' => $cookie]))->body)->toContain('this post goes live on');
    $past = $app->handle(new Request('POST', '/admin/posts', [], $headers,
        http_build_query(['_token' => $token, 'title' => 'Too late', 'body' => 'x', 'status' => 'scheduled', 'publish_at' => '2020-01-01T10:00'])));
    expect($past->status)->toBe(422);

    // the time comes: the next request publishes it
    $app->db->run("UPDATE posts SET publish_at = '2020-01-01 10:00:00' WHERE id = ?", [$id]);
    $page = $app->handle(new Request('GET', '/posts/next-week', [], ['user-agent' => 'Mozilla/5.0 (reader)']));
    expect($page->status)->toBe(200);
    $app->handle(new Request('GET', '/posts/next-week', [], ['user-agent' => 'Googlebot/2.1']));
    expect($app->handle(new Request('GET', '/feed.xml'))->body)->toContain('next-week');

    $stats = $app->handle(new Request('GET', '/admin/stats', [], ['cookie' => $cookie]))->body;
    expect($stats)->toContain('<a href="/posts/next-week">Next week</a></td><td class="num">1</td>');
});

test('bulk actions: a confirmation step, then publish and delete', function () {
    $app = blog();
    [$cookie, $token] = login($app);
    $headers = ['cookie' => $cookie, 'content-type' => 'application/x-www-form-urlencoded'];
    foreach (['One', 'Two'] as $title) {
        $app->handle(new Request('POST', '/admin/posts', [], $headers, http_build_query(['_token' => $token, 'title' => $title, 'body' => 'x', 'status' => 'draft'])));
    }
    $ids = array_map('strval', array_column($app->db->all('SELECT id FROM posts ORDER BY id'), 'id'));
    $ask = $app->handle(new Request('POST', '/admin/posts/bulk', [], $headers, http_build_query(['_token' => $token, 'action' => 'publish', 'ids' => $ids])));
    expect($ask->status)->toBe(200);
    expect($ask->body)->toContain('Publish 2 posts now?');
    expect($app->handle(new Request('GET', '/posts/one'))->status)->toBe(404);
    $done = $app->handle(new Request('POST', '/admin/posts/bulk', [], $headers, http_build_query(['_token' => $token, 'action' => 'publish', 'confirm' => '1', 'ids' => $ids])));
    expect($done->status)->toBe(303);
    expect($app->handle(new Request('GET', '/posts/one'))->status)->toBe(200);
    $noToken = $app->handle(new Request('POST', '/admin/posts/bulk', [], $headers, http_build_query(['action' => 'delete', 'confirm' => '1', 'ids' => $ids])));
    expect($noToken->status)->toBe(419);
    $app->handle(new Request('POST', '/admin/posts/bulk', [], $headers, http_build_query(['_token' => $token, 'action' => 'delete', 'confirm' => '1', 'ids' => $ids])));
    expect((int)$app->db->value('SELECT COUNT(*) FROM posts'))->toBe(0);
});

test('feeds and the sitemap: ETag, Last-Modified, 304, a new ETag when a post changes', function () {
    $app = blog();
    [$cookie, $token] = login($app);
    foreach (['/feed.xml', '/atom.xml', '/sitemap.xml'] as $url) {
        $first = $app->handle(new Request('GET', $url));
        $etag = $first->headers['ETag'] ?? '';
        expect(strlen($etag))->toBe(34);
        expect($first->headers['Last-Modified'] ?? '')->toContain(' GMT');
        $again = $app->handle(new Request('GET', $url, [], ['if-none-match' => $etag]));
        expect($again->status)->toBe(304);
        expect($again->body)->toBe('');
        expect($app->handle(new Request('GET', $url, [], ['if-modified-since' => $first->headers['Last-Modified']]))->status)->toBe(304);
    }
    $etag = $app->handle(new Request('GET', '/feed.xml'))->headers['ETag'];
    $app->handle(new Request('POST', '/admin/posts', [], ['cookie' => $cookie, 'content-type' => 'application/x-www-form-urlencoded'],
        http_build_query(['_token' => $token, 'title' => 'Fresh', 'body' => 'New.', 'published' => '1'])));
    $changed = $app->handle(new Request('GET', '/feed.xml', [], ['if-none-match' => $etag]));
    expect($changed->status)->toBe(200);
    expect($changed->body)->toContain('/posts/fresh');
});
