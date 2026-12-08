<?php
// eval() interpreter benchmark: string building (.=, interpolation, concatenation) and string functions.
$n = 299999 + count($argv);
$code = <<<'PHP'
$s = '';
for ($i = 0; $i < @N@; $i++) {
    $s .= "item $i;";
    if ($i % 3 === 0) { $s .= 'x' . $i . '-'; }
}
$t = '';
foreach (explode(';', substr($s, 0, 200000)) as $part) {
    $t .= strtoupper($part) . ',';
}
$h = 0;
for ($i = 0, $len = strlen($t); $i < $len; $i += 97) { $h = ($h * 31 + ord($t[$i])) % 1000003; }
return strlen($s) . ' ' . strlen($t) . ' ' . $h . ' ' . md5($s);
PHP;
echo 'strings: ', eval(str_replace('@N@', (string)$n, $code)), "\n";
