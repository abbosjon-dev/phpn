<?php

use App\Stores\Hisob;
use Phpn\App;

$app = new App(title: 'Hot', width: 360, height: 640, transition: 'none');
$app->provide(new Hisob());
$app->route('/', 'pages/Bosh');
$app->route('/ikki/{id}', 'pages/Ikki');
$app->run();
