<?php
// __APP_TITLE__ — reader app for the blog's JSON API.  phpn run  |  phpn build --target web -o dist/index.html  |  phpn apk
// Start the server first: phpn run server.php (the app reads http://127.0.0.1:8080, or BLOG_SERVER)

use App\Stores\BlogStore;
use Phpn\App;

$app = new App(
    title: '__APP_TITLE__',
    width: 420,
    height: 760,
    theme: Theme(primary: '#0F766E', radius: 12),
);

$app->provide(new BlogStore());

$app->route('/', 'pages/Home');
$app->route('/post/{slug}', 'pages/Post');

$app->run();
