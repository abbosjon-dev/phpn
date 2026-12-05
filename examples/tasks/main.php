<?php
// Tasks — app (Linux, Windows, macOS, Android).  phpn run main.php  |  phpn apk main.php

use App\Stores\AuthStore;
use App\Stores\TaskStore;
use Phpn\App;

$app = new App(
    title: 'Tasks',
    width: 420,
    height: 760,
    locale: 'en',  // UI language: lang/en.json (switchable in Settings: en / uz)
    // a few base colors — the rest (hover, soft backgrounds, dark mode) is derived
    theme: Theme(primary: '#7C3AED', radius: 14),
);

$app->provide(new AuthStore()); // first: restores the saved API token before TaskStore starts syncing
$app->provide(new TaskStore());

$app->route('/', 'pages/Home');
$app->route('/task/{id}', 'pages/Detail');
$app->route('/settings', 'pages/Settings');
$app->route('/login', 'pages/Login');

$app->run();
