<?php
class Comp {
    public function __construct(public string $type = 'info', public ?string $title = null, public int $n = 1) {}
    public static function make(...$data) { return new static(...$data); }
    public static function pick(string $a = 'A', string $b = 'B') { return "$a/$b"; }
    public function m(int $x = 0, int $y = 0, ...$rest) { return "$x,$y," . json_encode($rest); }
    public static function resolve(array $data) {
        $params = ['type', 'title'];
        return new static(...array_intersect_key($data, array_flip($params)));
    }
}
class Sub extends Comp {}
$c = new Comp(...['title' => 'Hi', 'type' => 'warn']);
echo $c->type, ' ', $c->title, ' ', $c->n, "\n";
$c = Sub::resolve(['title' => 'T', 'junk' => 1]);
echo get_class($c), ' ', $c->type, ' ', $c->title, "\n";
echo Comp::pick(...['b' => 'bee']), "\n";
$name = 'pick';
echo Comp::$name(...['b' => 'x', 'a' => 'y']), "\n";
echo $c->m(...['y' => 5]), "\n";
echo $c->m(1, ...['y' => 5, 'z' => 9]), "\n";
$args = [3, 'y' => 4];
echo $c->m(...$args), "\n";
$cls = 'Sub';
$o = new $cls(...['n' => 7]);
echo $o->n, ' ', $o->type, "\n";
echo call_user_func_array([$c, 'm'], ['y' => 2, 'x' => 1]), "\n";
