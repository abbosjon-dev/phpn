<?php

use Phpn\App;

$app = new App(title: 'Gestures', width: 360, height: 640, transition: 'none');
$app->route('/', 'Home');
$app->run();
