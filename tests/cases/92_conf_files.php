<?php
// File and stream functions, error_get_last(), deprecations and small std additions
$dir = sys_get_temp_dir() . '/phpn92_' . getmypid();
@mkdir($dir);
$f = "$dir/data.txt";
var_dump(file_put_contents($f, "10 apples\n20 pears\n"));
$h = fopen($f, 'r');
var_dump(fscanf($h, "%d %s"), fscanf($h, "%d %s", $n, $what), $n, $what, fscanf($h, "%d"));
fclose($h);
var_dump(@file_get_contents("$dir/missing"));
$e = error_get_last();
var_dump($e['type'], $e['message']);
error_clear_last();
var_dump(error_get_last());
$ctx = stream_context_create(['http' => ['method' => 'POST']]);
var_dump(get_resource_type($ctx), stream_context_get_options($ctx));
stream_context_set_option($ctx, 'http', 'timeout', 5);
var_dump(stream_context_get_options($ctx)['http']['timeout']);
var_dump(is_array(stream_context_get_params($ctx)));
var_dump(ini_get('include_path') !== false, set_include_path('.' . PATH_SEPARATOR . $dir) !== false, get_include_path() === '.' . PATH_SEPARATOR . $dir);
$d = dir($dir);
var_dump($d instanceof Directory, $d->path === $dir);
$names = [];
while (($ent = $d->read()) !== false) {
    $names[] = $ent;
}
$d->close();
sort($names);
var_dump($names);
unlink($f);
rmdir($dir);

var_dump(E_STRICT);
var_dump(DATE_RFC7231);
var_dump(memory_reset_peak_usage());
var_dump(assert_options(ASSERT_ACTIVE));
