<?php
// phpn test — the reader app, driven headlessly by a UI script; no server runs, so the app shows the error

use App\Stores\BlogStore;

putenv('BLOG_SERVER=http://127.0.0.1:9');
file_put_contents('ui.txt', "wait 400\n");
putenv('PHPN_UI_SCRIPT=ui.txt');
require __DIR__ . '/../main.php';

test('the app starts on the post list and reports an unreachable server', function () {
    expect(app()->path())->toBe('/');
    $blog = app()->store(BlogStore::class);
    expect($blog->posts)->toBe([]);
    expect($blog->loading)->toBeFalse();
    expect($blog->error)->toContain('Cannot reach the blog server');
});
