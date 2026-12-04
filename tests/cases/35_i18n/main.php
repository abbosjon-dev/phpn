<?php

use Phpn\App;

$app = new App(title: 'Til', width: 360, height: 640, transition: 'none', locale: 'uz');
$app->route('/', 'pages/Bosh');
$app->run();
