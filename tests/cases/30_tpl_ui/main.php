<?php

use App\Stores\Counter;
use Phpn\App;

$app = new App(title: 'Test', width: 360, height: 640, theme: Theme(primary: '#0EA5E9'));
$app->provide(new Counter(10));
$app->route('/', 'pages/Home');
$app->route('/product/{id}/{name}', 'pages/Product');
$app->run();
