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
