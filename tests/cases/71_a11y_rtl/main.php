<?php

use Phpn\App;

// Accessibility (the semantic tree: roles, labels, values, states, bounds, actions; "dump a11y" prints it, "a11y"
// performs an assistive technology action) and right-to-left layout (dir=rtl, mirrored rows and icons, bidi text,
// Arabic letter shaping).
$app = new App(title: 'A11y and RTL', width: 360, height: 640, transition: 'none');
$app->route('/', 'pages/Home');
$app->route('/rtl', 'pages/Rtl');
$app->run();
