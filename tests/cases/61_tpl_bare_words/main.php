<?php

// .tpl attribute values: a bare word is a string (icon=search), even when the {script} has a function of that name;
// only event attributes and component props typed callable take the script function (click=search).

use Phpn\App;

$app = new App(title: 'Bare words', width: 360, height: 640);
$app->route('/', 'pages/Home');
$app->run();
