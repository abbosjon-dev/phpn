<?php
// Laravel components built with phpn (tests/packages.php, docs/language/laravel-compat.md): the output must match PHP.
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/support.php';     // illuminate/collections, support (Str, Arr, Carbon), container, events
require __DIR__ . '/validation.php';  // illuminate/validation with illuminate/translation
require __DIR__ . '/views.php';       // illuminate/view: Blade views compiled at run time, run by the eval() interpreter
