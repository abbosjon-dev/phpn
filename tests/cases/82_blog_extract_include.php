<?php
// extract($data) + include of a template chosen at run time (the plain PHP view pattern of examples/blog): the
// variables extract() makes are visible to the included file even when the including function never names them;
// isset($this) in a file included outside an object is false.

final class View
{
    public function render(string $__template, array $__data): string
    {
        extract($__data, EXTR_SKIP);
        ob_start();
        try {
            include __DIR__ . '/inc/blog/' . $__template . '.php';
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string)ob_get_clean();
    }

    public function e(mixed $v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES);
    }

    /** extract() without flags; the template sets a variable the method reads back */
    public function withVars(array $data): array
    {
        $out = $vars = $r = null;
        $file = 'vars';
        extract($data);
        ob_start();
        $r = include __DIR__ . "/inc/blog/$file.php";
        $out = ob_get_clean();
        $vars = get_defined_vars();
        unset($vars['data'], $vars['out'], $vars['r'], $vars['file']);
        ksort($vars);
        return [$out, $r, $vars + ['compact' => compact('a', 'made')]];
    }
}

function plain(string $name, array $vars): string
{
    $n = extract($vars, EXTR_PREFIX_ALL, 'v');
    ob_start();
    include __DIR__ . "/inc/blog/$name.php";
    return "[$n] " . ob_get_clean();
}

$view = new View();
echo $view->render('page', ['title' => 'Hello <b>', 'items' => ['one', 'two'], '__template' => 'ignored (EXTR_SKIP)']);
echo $view->render('page', ['title' => 'Empty', 'items' => []]);
[$out, $r, $vars] = $view->withVars(['a' => 1, 'b' => [2, 3], 'c' => null]);
echo $out, 'return: ', json_encode($r), "\nvars: ", json_encode($vars), "\n";
echo plain('prefixed', ['x' => 'ex', 'y' => 42, 7 => 'numeric']);

// the same template from a closure and from a static method
$fn = function (array $d): string {
    extract($d);
    ob_start();
    include __DIR__ . '/inc/blog/' . 'prefixed' . '.php';
    return ob_get_clean();
};
echo $fn(['v_x' => 'closure', 'v_y' => 1]);

final class Mailer
{
    public static function body(array $d): string
    {
        extract($d);
        return include __DIR__ . '/inc/blog/' . 'text' . '.php';
    }
}
echo Mailer::body(['name' => 'Ada', 'count' => 3]), "\n";
