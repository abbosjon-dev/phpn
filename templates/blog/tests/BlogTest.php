<?php
// phpn test — server.php is called in-process (no network, a fresh database for this file)

use App\Models\Post;
use Phpn\Http\Request;
use Phpn\Web\Site;

require __DIR__ . '/../server.php';

const ADMIN = ['Authorization' => 'Basic YWRtaW46c2VjcmV0']; // admin:secret

/** an HTML form post (application/x-www-form-urlencoded), as a browser sends it */
function form(string $path, array $fields, array $headers = []): \Phpn\Http\Response
{
    $h = ['content-type' => 'application/x-www-form-urlencoded'];
    foreach ($headers as $k => $v) {
        $h[strtolower($k)] = $v;
    }
    return Site::$server->handle(new Request('POST', $path, [], $h, http_build_query($fields)));
}

test('the home page lists published posts, newest first, five per page', function () {
    fake()->seed(1);
    Post::factory()->count(6)->sequence(fn ($s) => ['title' => "Post number {$s->index}", 'published_at' => 1700000000 + $s->index])->create();
    Post::factory()->draft()->create(['title' => 'Secret draft']);
    $r = get('/');
    expect($r)->toHaveStatus(200);
    expect($r->body)->toContain('Post number 5')->toContain('Page 1 of 2')->toContain('?page=2');
    expect($r->body)->not()->toContain('Post number 0');
    expect($r->body)->not()->toContain('Secret draft');
    expect(get('/?page=2')->body)->toContain('Post number 0');
});

test('a post page renders markdown; drafts and unknown slugs are 404', function () {
    $post = Post::factory()->create(['title' => 'Hello markdown', 'body' => "Some **bold** text\n\n- a list"]);
    $post->syncTags('php, Native Apps');
    $r = get("/posts/{$post->slug}");
    expect($r)->toHaveStatus(200);
    expect($r->body)->toContain('<strong>bold</strong>')->toContain('<ul><li>a list</li></ul>')->toContain('href="/tags/native-apps"');
    $draft = Post::factory()->draft()->create();
    expect(get("/posts/{$draft->slug}"))->toHaveStatus(404);
    expect(get('/posts/nope'))->toHaveStatus(404);
});

test('tag pages list the tagged posts', function () {
    $r = get('/tags/native-apps');
    expect($r)->toHaveStatus(200);
    expect($r->body)->toContain('Posts tagged #Native Apps')->toContain('Hello markdown');
    expect(get('/tags/unknown'))->toHaveStatus(404);
});

test('comments: a valid form redirects back, an invalid one shows the errors', function () {
    $r = form('/posts/hello-markdown/comments', ['author' => 'Ann', 'body' => 'Nice post!']);
    expect($r)->toHaveStatus(302);
    expect($r->headers['Location'])->toBe('/posts/hello-markdown#comments');
    expect(get('/posts/hello-markdown')->body)->toContain('Ann')->toContain('Nice post!')->toContain('1 comment');
    $bad = form('/posts/hello-markdown/comments', ['author' => '', 'body' => 'x']);
    expect($bad)->toHaveStatus(422);
    expect($bad->body)->toContain('author is required')->toContain('body must be at least 2 characters');
});

test('the RSS feed has the published posts', function () {
    $r = get('/feed.xml', ['Host' => 'blog.test']);
    expect($r)->toHaveStatus(200);
    expect($r->headers['Content-Type'])->toContain('rss+xml');
    expect($r->body)->toContain('<rss version="2.0">')->toContain('<link>http://blog.test/posts/hello-markdown</link>')
        ->toContain('&lt;strong&gt;bold&lt;/strong&gt;');
    expect($r->body)->not()->toContain('Secret draft');
});

test('the admin area asks for a password', function () {
    expect(get('/admin'))->toHaveStatus(401);
    expect(get('/admin', ['Authorization' => 'Basic ' . base64_encode('admin:wrong')]))->toHaveStatus(401);
    expect(get('/admin', ADMIN))->toHaveStatus(200);
});

test('admin: create, validate, edit and delete a post', function () {
    expect(get('/admin/posts/new', ADMIN)->body)->toContain('New post');
    $bad = form('/admin/posts', ['title' => '', 'body' => ''], ADMIN);
    expect($bad)->toHaveStatus(422);
    expect($bad->body)->toContain('title is required')->toContain('body is required');

    $r = form('/admin/posts', ['title' => 'Release notes!', 'body' => '# v1', 'tags' => 'news, php', 'published' => '1'], ADMIN);
    expect($r)->toHaveStatus(302);
    $post = Post::where('slug', 'release-notes')->first();
    expect($post?->published)->toBeTrue();
    expect($post->tagList())->toBe('news, php');
    expect(get('/posts/release-notes')->body)->toContain('<h1>v1</h1>');

    expect(get("/admin/posts/{$post->id}/edit", ADMIN)->body)->toContain('Release notes!')->toContain('news, php');
    form("/admin/posts/{$post->id}", ['title' => 'Release notes', 'body' => 'Updated', 'tags' => 'news'], ADMIN);
    $post = Post::find($post->id);
    expect($post->body)->toBe('Updated');
    expect($post->published)->toBeFalse();
    expect($post->tagList())->toBe('news');
    expect(get('/posts/release-notes'))->toHaveStatus(404);

    expect(form("/admin/posts/{$post->id}/delete", [], ADMIN))->toHaveStatus(302);
    expect(Post::find($post->id))->toBeNull();
    expect(form('/admin/posts/999/delete', [], ADMIN))->toHaveStatus(404);
});

test('slugs stay unique', function () {
    Post::factory()->create(['title' => 'Same title', 'slug' => 'same-title']);
    expect(Post::uniqueSlug('Same title'))->toBe('same-title-2');
    expect(Post::uniqueSlug('  !!! '))->toBe('post');
});

test('the demo seeder fills the blog', function () {
    Phpn\Seeder::seed();
    expect(Post::bySlug('welcome')?->tagList())->toBe('news, phpn');
    expect(get('/')->body)->toContain('Welcome to');
});
