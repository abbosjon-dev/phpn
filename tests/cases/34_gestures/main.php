<?php

use Phpn\App;

$app = new App(title: 'Imo', width: 360, height: 640, transition: 'none');
$app->route('/', 'Bosh');
$app->run();
