<?php

use Phpn\App;

// Drag and drop (a reorderable {list} with handles, draggable nodes and drop targets, files dropped from the OS)
// and IME composition (preedit shown at the caret, commit, cancel, the caret rect reported to the input method).
$app = new App(title: 'Drag and drop', width: 360, height: 640, transition: 'none');
$app->onDrop(function (array $paths): void {
    echo 'app files: ' . implode(', ', $paths) . "\n";
});
$app->route('/', 'pages/Home');
$app->run();
