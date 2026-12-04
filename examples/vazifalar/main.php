<?php
// Vazifalar — ilova (Linux, Windows, macOS, Android).  phpn run main.php  |  phpn apk main.php

use App\Stores\VazifaStore;
use Phpn\App;

$app = new App(
    title: 'Vazifalar',
    width: 420,
    height: 760,
    // bir nechta rang — qolgani (hover, yumshoq fon, tungi rejim) avtomatik
    theme: Theme(primary: '#7C3AED', radius: 14),
);

$app->provide(new VazifaStore());

$app->route('/', 'pages/Bosh');
$app->route('/vazifa/{id}', 'pages/Tafsilot');
$app->route('/sozlamalar', 'pages/Sozlamalar');

$app->run();
