<?php
// CI check of http()->async() on iOS (the socket transport, lib/fetch_sock.php + runtime/mod_fetch_thread.c worker
// threads) in the simulator: tapping Load starts two concurrent requests to tests/cases/42_fetch_async/server.php;
// the UI keeps running while they are in flight. Progress goes to stderr ("async: ..."), which CI waits for.
// Server: PHPN_DEMO_SERVER (in the simulator: SIMCTL_CHILD_PHPN_DEMO_SERVER), default http://127.0.0.1:8765.
// Linux check: php tests/cases/42_fetch_async/server.php 8765 & bin/phpn build tools/ios-async-demo --ui headless -o /tmp/x/demo
//   (echo "resize 402 778"; cat tools/ios-async-demo/ui.txt) > /tmp/x/s.txt && PHPN_UI_SCRIPT=/tmp/x/s.txt /tmp/x/demo

use App\Stores\Feed;
use Phpn\App;

$app = new App(title: 'Async', width: 402, height: 778);
$app->provide(new Feed((string)(getenv('PHPN_DEMO_SERVER') ?: 'http://127.0.0.1:8765')));
$app->route('/', 'pages/Home');
$app->run();
