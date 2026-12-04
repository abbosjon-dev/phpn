<?php

use Phpn\App;

$app = new App(title: 'Language', width: 360, height: 640, transition: 'none', locale: 'uz');
$app->route('/', 'pages/Home');
$app->run();
