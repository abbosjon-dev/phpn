<?php

use Phpn\App;

$app = new App(title: 'Sheet, tabs, dates', width: 360, height: 640, transition: 'none');
$app->route('/', 'pages/Home');
$app->route('/dates', 'pages/Dates');
$app->route('/profile', 'pages/Profile');
$app->route('/item/{id}', 'pages/Item');
$app->run();
