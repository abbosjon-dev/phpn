<?php
// phpn-test: server ../42_fetch_async/server.php — http()->async() in a UI app: while a slow request (600 ms) is in
// flight the loop keeps drawing (the spinner re-renders the page) and handling taps; the result lands in the store.

use App\Stores\Feed;
use Phpn\App;

$app = new App(title: 'Async', width: 360, height: 640);
$app->provide(new Feed((string)getenv('PHPN_TEST_SERVER')));
$app->route('/', 'pages/Home');
$app->run();
