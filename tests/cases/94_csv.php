<?php
// fgetcsv() / fputcsv() / str_getcsv() (php_fgetcsv), the $escape deprecation, SplFileObject CSV flags
var_dump(str_getcsv('a,"b ""c""",d', ',', '"', '\\'));
var_dump(str_getcsv('x;"multi' . "\n" . 'line";  "sp" ', ';', '"', ''));
var_dump(str_getcsv('', ',', '"', ''));
var_dump(str_getcsv('a,b'));
$f = fopen('php://memory', 'w+');
foreach ([['a', 'b c', 'd"e'], ['x\\"y', "new\nline", ''], [1, 2.5, true, null]] as $row) {
    var_dump(fputcsv($f, $row, ',', '"', '\\'));
}
fwrite($f, "\n\"unterminated,field\n");
rewind($f);
echo stream_get_contents($f);
rewind($f);
while (($r = fgetcsv($f, null, ',', '"', '\\')) !== false) {
    var_dump($r);
}
fclose($f);
try {
    str_getcsv('a', ',,', '"', '');
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}
try {
    str_getcsv('a', ',', '"', 'ab');
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}

$o = new SplTempFileObject();
$o->setCsvControl(';', "'", '');
var_dump($o->getCsvControl());
$o->fputcsv(['a;b', "it's", 'c']);
$o->fputcsv([]);
$o->fwrite("\n1;2;3\n");
$o->rewind();
$o->setFlags(SplFileObject::READ_CSV);
foreach ($o as $n => $row) {
    echo $n, ': ', json_encode($row), "\n";
}
$o->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD | SplFileObject::DROP_NEW_LINE);
foreach ($o as $n => $row) {
    echo $n, ': ', json_encode($row), "\n";
}
try {
    $o->setCsvControl('ab');
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}
$p = new SplTempFileObject();
$p->fputcsv(['q']);
$p->rewind();
var_dump($p->fgetcsv());
