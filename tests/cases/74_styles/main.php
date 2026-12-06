<?php

use Phpn\App;

// Styles (styles.php): type, class and type.class selectors, a child combinator, specificity (inline attributes win),
// inherited text properties, state variants (:hover, :pressed, :checked) driven by the script, @dark, breakpoints
// (the script resizes the window), utility classes and custom color tokens. "dump styles" prints every styled node
// with its resolved style properties and bounds.
$app = new App(title: 'Styles', width: 360, height: 640, transition: 'none', theme: Theme(primary: '#0F766E', accent: '#F59E0B'));
$app->route('/', 'pages/Home');
$app->run();
