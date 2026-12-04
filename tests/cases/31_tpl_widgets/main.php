<?php

use Phpn\App;

$app = new App(title: 'Widgets', width: 360, height: 640, transition: 'none');
$app->route('/', 'pages/Home');
$app->run();
