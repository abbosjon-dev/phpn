<?php

use Phpn\App;

$app = new App(title: 'Vidjetlar', width: 360, height: 640, transition: 'none');
$app->route('/', 'pages/Bosh');
$app->run();
