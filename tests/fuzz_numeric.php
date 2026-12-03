<?php
// Tasodifiy sonli dastur generatori: tur chiqarishni PHP bilan solishtirish uchun
// Foydalanish: tests/fuzz.sh 300  (tasodifiy sonli dasturlarni PHP va phpn bilan solishtirish)
mt_srand((int)$argv[1]);
$ops = ['+', '-', '*', '/', '%', '&', '|', '^', '<<', '>>', '**'];
function lit(): string {
    return match (mt_rand(0, 7)) {
        0 => (string)mt_rand(-5, 5), 1 => (string)mt_rand(0, 100), 2 => 'PHP_INT_MAX', 3 => (string)(mt_rand(-50, 50) / 4),
        4 => '0.5', 5 => (string)mt_rand(1, 3), 6 => '1e18', default => (string)mt_rand(-1000, 1000),
    };
}
function ex(array $vars, int $d): string {
    global $ops;
    if ($d <= 0 || mt_rand(0, 3) === 0) return mt_rand(0, 1) && $vars ? '$' . $vars[array_rand($vars)] : lit();
    $r = mt_rand(0, 9);
    if ($r === 0) return '(- ' . ex($vars, $d - 1) . ')';
    if ($r === 1) return '((int)' . ex($vars, $d - 1) . ')';
    if ($r === 2) return '((float)' . ex($vars, $d - 1) . ')';
    if ($r === 3) return '(' . ex($vars, $d - 1) . ' < ' . ex($vars, $d - 1) . ' ? ' . ex($vars, $d - 1) . ' : ' . ex($vars, $d - 1) . ')';
    $op = $ops[array_rand($ops)];
    if (in_array($op, ['%', '&', '|', '^', '<<', '>>'])) {
        // bitli amallar float bilan deprecation beradi — int'ga keltiramiz
        return '(((int)' . ex($vars, $d - 1) . ") $op ((int)" . ex($vars, $d - 1) . ($op === '<<' || $op === '>>' ? ' & 63' : '') . '))';
    }
    if ($op === '**') return '(' . ex($vars, $d - 1) . ' ** ' . mt_rand(0, 3) . ')';
    return '(' . ex($vars, $d - 1) . " $op " . ex($vars, $d - 1) . ')';
}
$out = "<?php\n";
for ($f = 0; $f < 6; $f++) {
    $pt = ['int', 'float'][mt_rand(0, 1)];
    $vars = ['a', 'b'];
    $body = "    \$x = " . ex($vars, 2) . ";\n";
    $vars[] = 'x';
    $body .= "    \$y = " . ex($vars, 2) . ";\n";
    $vars[] = 'y';
    $n = mt_rand(1, 20);
    $body .= "    for (\$i = 0; \$i < $n; \$i++) {\n        \$x = " . ex(array_merge($vars, ['i']), 3) . ";\n";
    $body .= "        \$y += " . ex(array_merge($vars, ['i']), 2) . ";\n";
    $body .= "        if (\$x > 1e100 || \$x < -1e100) \$x = 1;\n        if (\$y > 1e100 || \$y < -1e100 || \$y != \$y) \$y = 2;\n    }\n";
    $body .= "    \$z = \$x <=> \$y;\n    \$c = \$i;\n    \$c++;\n";
    $body .= "    var_dump(\$x, \$y, \$z, \$c, \$x == \$y, \$x < \$y, \$i >= $n);\n";
    $out .= "function f$f($pt \$a, $pt \$b): void\n{\n$body}\n";
    $out .= "foreach ([[" . lit() . ", " . lit() . "], [3, 7], [-2, 5]] as [\$p, \$q]) { try { f$f(\$p, \$q); } catch (\\Throwable \$e) { echo get_class(\$e), ': ', \$e->getMessage(), \"\\n\"; } }\n";
}
echo $out;
