<?php
// __APP_TITLE__ — chat app.  phpn run  |  phpn build --target web -o dist/index.html  |  phpn apk
// Start the server first: phpn run server.php (the app connects to http://127.0.0.1:8080, or CHAT_SERVER)

use App\Stores\ChatStore;
use Phpn\App;

$app = new App(
    title: '__APP_TITLE__',
    width: 420,
    height: 760,
    theme: Theme(primary: '#2563EB', radius: 14),
);

$app->provide(new ChatStore());

$app->route('/', 'pages/Rooms');
$app->route('/room/{id}', 'pages/Room');

$app->run();
