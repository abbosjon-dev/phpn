<?php
// phpn test — the JSON API the reader app uses

use App\Models\Post;

require __DIR__ . '/../server.php';

test('lists published posts with tags, paginated', function () {
    fake()->seed(2);
    foreach (Post::factory()->count(7)->create() as $post) {
        $post->syncTags('php');
    }
    Post::factory()->draft()->create();
    expect(get('/api/posts'))->toHaveStatus(200)->toHaveJson(['page' => 1, 'perPage' => 5, 'total' => 7, 'lastPage' => 2]);
    $data = json_decode(get('/api/posts?page=2')->body, true);
    expect($data['data'])->toHaveCount(2);
    expect($data['data'][0])->toHaveKey('excerpt');
    expect($data['data'][0])->not()->toHaveKey('body');
    expect($data['data'][0]['tags'])->toBe(['php']);
    expect(json_decode(get('/api/posts?tag=php')->body, true)['total'])->toBe(7);
    expect(json_decode(get('/api/posts?tag=none')->body, true)['total'])->toBe(0);
});

test('one post: markdown, html and comments', function () {
    $post = Post::factory()->create(['title' => 'Api post', 'body' => '**Hi**']);
    expect(get("/api/posts/{$post->slug}"))->toHaveStatus(200)
        ->toHaveJson(['title' => 'Api post', 'body' => '**Hi**', 'html' => '<p><strong>Hi</strong></p>', 'comments' => []]);
    expect(get('/api/posts/missing'))->toHaveStatus(404);
});

test('adds a comment, validates it', function () {
    expect(post('/api/posts/api-post/comments', ['author' => 'Bo', 'body' => 'Thanks!']))
        ->toHaveStatus(201)->toHaveJson(['author' => 'Bo', 'body' => 'Thanks!']);
    expect(post('/api/posts/api-post/comments', ['author' => 'Bo']))
        ->toHaveStatus(422)->toHaveJson(['errors' => ['body' => 'body is required']]);
    expect(json_decode(get('/api/posts/api-post')->body, true)['comments'])->toHaveCount(1);
    expect(get('/api/tags'))->toHaveJson([['name' => 'php', 'slug' => 'php']]);
});
