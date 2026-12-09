<?php
$f = 1/3; $g = 0.1 + 0.2; $h = 1e100; $i = -0.0; $j = 123456789.12345678;
function show($f, $g, $h, $j) {
    echo $f, " ", $g, " ", $h, " ", $j, "\n";
    var_dump($f, $g); var_export($g); echo "\n";
    echo json_encode([$f, $g, $h]), "\n";
    echo serialize($g), "\n";
    print_r([$g]); echo strval($g), " ", (string)$j, " ", "$g", "\n";
    printf("%s %.3f\n", $g, $g);
}
show($f, $g, $h, $j);
var_dump(ini_get('precision'), ini_get('serialize_precision'));
var_dump(ini_set('precision', '5'));
show($f, $g, $h, $j);
ini_set('serialize_precision', '10');
show($f, $g, $h, $j);
ini_set('precision', '-1');
show($f, $g, $h, $j);
ini_set('precision', '17'); ini_set('serialize_precision', '17');
show($f, $g, $h, $j);
ini_set('precision', '0');
show($f, $g, $h, $j);
var_dump(ini_get('precision'), ini_get('serialize_precision'));
ini_restore('precision'); ini_restore('serialize_precision');
show($f, $g, $h, $j);
