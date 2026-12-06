<?php
// phpn-test: native-only (runs the compiler: `php bin/phpn check` on small projects it writes)

// Compile-time checks of styles.php and of class names in templates: every mistake is an error with file:line.
$phpn = dirname(dirname(dirname(getcwd()))) . '/bin/phpn'; // the tests run in their own folder
$dir = sys_get_temp_dir() . '/phpn-styles-errors-' . getmypid();
@mkdir("$dir/views/pages", 0777, true);
file_put_contents("$dir/phpn.json", "{\"name\": \"test/styles-errors\"}\n");
file_put_contents("$dir/main.php", "<?php\nuse Phpn\\App;\n\$app = new App(title: 'x', theme: Theme(accent: '#F59E0B'));\n\$app->route('/', 'pages/Home');\n\$app->run();\n");

$good = "    'card.task' => ['pad' => 16, ':hover' => ['bg' => 'primary_soft']],\n";
$cases = [
    'unknown property' => [$good . "    '.note' => [\n        'size' => 12,\n        'colr' => 'muted',\n    ],\n", 'task'],
    'unknown widget' => ["    'crad.task' => ['pad' => 4],\n", 'task'],
    'bad color' => ["    '.x' => ['bg' => 'blu'],\n", ''],
    'bad value' => ["    '.x' => ['shadow' => 9],\n", ''],
    'unknown state' => ["    'button' => [':hovr' => ['bg' => 'primary']],\n", ''],
    'state in selector' => ["    'row:hover > button' => ['small' => true],\n", ''],
    'unknown variant' => ["    'button' => ['@xl' => ['small' => true]],\n", ''],
    'behaviour' => ["    'button' => ['click' => 'save'],\n", ''],
    'font family' => ["    'text' => ['font' => 'Inter'],\n", ''],
    'bad selector' => ["    'card#main' => ['pad' => 4],\n", ''],
    'bad token' => ["    '@tokens' => ['brand' => 'purple'],\n", ''],
    'unknown class' => [$good, 'tsk'],
    'unknown utility' => [$good, 'task p-x'],
    'unknown color utility' => [$good, 'bg-brand'],
    'custom colors are fine' => [$good, 'task bg-accent md:hidden hover:text-primary'],
];
foreach ($cases as $name => [$sheet, $class]) {
    file_put_contents("$dir/styles.php", "<?php\n\nreturn [\n$sheet];\n");
    $attr = $class !== '' ? " class=\"$class\"" : '';
    file_put_contents("$dir/views/pages/Home.tpl", "{scaffold}\n    {body}\n        {card$attr}{text}x{/text}{/card}\n    {/body}\n{/scaffold}\n");
    $out = [];
    exec('php ' . escapeshellarg($phpn) . ' check ' . escapeshellarg("$dir/main.php") . ' 2>&1', $out, $code);
    $msg = str_replace([(realpath($dir) ?: $dir) . '/', $dir . '/'], '', implode("\n", $out)); // macOS: /var is /private/var
    echo "$name: " . ($code === 0 ? 'ok' : $msg) . "\n";
}
foreach (['styles.php', 'main.php', 'phpn.json', 'views/pages/Home.tpl'] as $f) {
    @unlink("$dir/$f");
}
@rmdir("$dir/views/pages");
@rmdir("$dir/views");
@rmdir($dir);
