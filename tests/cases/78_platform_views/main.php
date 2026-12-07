<?php

use Phpn\App;

// Platform views ({webview}, {video}, {map}) on the headless backend: their boxes and visible parts follow layout,
// scrolling and overlays ("dump pviews"), native reports arrive as on_* callbacks ("pview ID EVENT DATA"), the
// fallbacks' actions open the browser. The second page turns native web views and videos on
// (PHPN_UI_PVIEW_NATIVE), so only their backdrops are drawn; a native map reports moves and marker taps.
$app = new App(title: 'Platform views', width: 360, height: 640, transition: 'none');
$app->route('/', 'pages/Home');
$app->route('/native', 'pages/Native');
$app->run();
