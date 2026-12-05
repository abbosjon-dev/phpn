<?php
// __APP_TITLE__ — admin app.  phpn run  |  phpn build --target web -o dist/index.html  |  phpn apk
// It talks to server.php (http://127.0.0.1:8080, or API_SERVER). phpn make:crud adds stores and pages at the markers.

use Phpn\App;

$app = new App(
    title: '__APP_TITLE__',
    width: 440,
    height: 780,
    theme: Theme(primary: '#7C3AED', radius: 12),
);

// phpn make:crud: providers

$app->route('/', 'pages/Home');
// phpn make:crud: pages

$app->run();
