<?php

use App\Stores\Hisoblagich;
use Phpn\App;

$app = new App(title: 'Test', width: 360, height: 640, theme: Theme(primary: '#0EA5E9'));
$app->provide(new Hisoblagich(10));
$app->route('/', 'pages/Bosh');
$app->route('/mahsulot/{id}/{nom}', 'pages/Mahsulot');
$app->run();
