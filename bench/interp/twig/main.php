<?php
// eval() interpreter benchmark: a Twig template created at run time (createTemplate): Twig compiles it to PHP when
// the program runs, and phpn runs that code in the interpreter, calling Twig's compiled runtime.
require __DIR__ . '/vendor/autoload.php';

$twig = new \Twig\Environment(new \Twig\Loader\ArrayLoader([]), ['autoescape' => 'html']);
$twig->addFilter(new \Twig\TwigFilter('shout', fn (string $s) => strtoupper($s) . '!'));
$tpl = $twig->createTemplate(<<<'TWIG'
<h1>{{ title|upper }}</h1>
<ul>
{% for u in users %}  <li class="{{ loop.index is odd ? 'odd' : 'even' }}">{{ loop.index }}. {{ u.name|title }} ({{ u.age }}){% if u.admin %} {{ 'admin'|shout }}{% endif %}</li>
{% endfor %}</ul>
{% set total = users|map(u => u.age)|reduce((a, b) => a + b, 0) %}<p>{{ total }} years, {{ users|length }} users, {{ note }}</p>
{% macro badge(label) %}<b>{{ label }}</b>{% endmacro %}{{ _self.badge(title) }}
TWIG);
$users = [];
for ($i = 0; $i < 20; $i++) {
    $users[] = ['name' => "user $i", 'age' => 20 + $i, 'admin' => $i % 5 === 0];
}
$len = 0;
for ($i = 0; $i < 3000; $i++) {
    $out = $tpl->render(['title' => "page $i", 'users' => $users, 'note' => '<a & b>']);
    $len += strlen($out);
}
echo $out, $len, "\n";
