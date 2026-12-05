<?php

use Phpn\App;

// Desktop input: clipboard (Ctrl/Cmd+C/X/V/A), caret and selection (arrows, Shift, mouse drag), Tab focus
// traversal, Enter on a focused button, wheel and trackpad scrolling. Headless backend: in-memory clipboard.
$app = new App(title: 'Desktop input', width: 360, height: 640, transition: 'none');
$app->route('/', 'pages/Home');
$app->run();
