<?php
// include/require with a path computed at run time: phpn compiles in the files the path pattern can match

$base = __DIR__ . '/inc/dyn';
foreach (['en', 'de', 'uz'] as $loc) {
    $t = require "$base/lang/$loc.php";
    echo $loc, ': ', $t['hello'], ' | ', implode(',', array_slice($t['months'], 0, 3)), ' | ', count($t['months']),
        ' | ', $t['plural'](1), '/', $t['plural'](5), ' | ', $t['file'], "\n";
}
echo 'suffix from uz.php: ', $suffix ?? 'unset', "\n";
echo json_encode((require $base . '/lang/' . 'en' . '.php')['formats']), "\n";

// a view: shares the caller's variables, both ways
function render(string $view, string $title, array $items): string
{
    $rendered = 10;
    $fromView = null;
    ob_start();
    $r = include __DIR__ . "/inc/dyn/views/$view.php";
    $html = ob_get_clean();
    return $html . "rendered=$rendered fromView=$fromView return=" . var_export($r, true);
}
echo render('card', 'Fish & Chips', ['cod', 'haddock']), "\n";

// $this inside a file included from a method
class Widget
{
    public string $name = 'gauge';

    public function show(string $file, int $count): string
    {
        return include __DIR__ . '/inc/dyn/views/' . $file . '.php';
    }
}
$w = new Widget();
echo $w->show('widget', 3), "\n";
echo $w->show('widget', 4), "\n";

// _once: one load per file, whichever include loaded it first
$path = "$base/lang/en.php";
$first = include_once $path;
echo is_array($first) ? 'array' : var_export($first, true), "\n";
var_dump(include_once $path);
var_dump(require_once $path);

// relative to the including file's directory
$name = 'de';
$t = include 'inc/dyn/lang/' . $name . '.php';
echo $t['hello'], "\n";

// a path built elsewhere ends at the same compiled file
$paths = array_map(fn ($l) => sprintf('%s/lang/%s.php', $base, $l), ['uz', 'en']);
foreach ($paths as $p) {
    echo (include $p)['hello'], "\n";
}
echo (include $base . '/lang/../lang/./uz.php')['hello'], "\n";

// a missing file: a warning and false (include), Error (require)
$r = @include "$base/lang/xx.php";
var_dump($r);
try {
    require "$base/lang/" . 'yy.php';
} catch (Error $e) {
    echo get_class($e), ': ', preg_replace('/\(include_path=.*\)/', '(include_path=...)', str_replace($base, '<base>', $e->getMessage())), "\n";
}
var_dump(file_exists("$base/lang/en.php"), is_file("$base/lang/zz.php"));
