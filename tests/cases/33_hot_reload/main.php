<?php

use App\Stores\Counter;
use Phpn\App;

$app = new App(title: 'Hot', width: 360, height: 640, transition: 'none');
$app->provide(new Counter());
$app->route('/', 'pages/Home');
$app->route('/second/{id}', 'pages/Second');
$app->run();
