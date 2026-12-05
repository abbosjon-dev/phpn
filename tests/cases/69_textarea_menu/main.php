<?php

use Phpn\App;

// Multi-line text area (wrapping, line-wise caret movement, selection across lines, Enter / Ctrl+Enter, auto-grow,
// max length, form binding) and context menus (right click and long press on inputs, custom {menu} on any node,
// keyboard navigation). Headless backend: in-memory clipboard.
$app = new App(title: 'Text area', width: 360, height: 640, transition: 'none');
$app->route('/', 'pages/Home');
$app->run();
