<?php
// output buffering through every output path, error/exception handlers, trigger_error, error_reporting, ini, shutdown functions
ob_start();
echo "hello ";
printf("%d-%s ", 42, 'x');
print_r([1]);
var_dump(true);
$c = ob_get_clean();
echo "captured: ", json_encode($c), "\n";
echo ob_get_level(), "\n";
ob_start(fn ($buf, $phase) => strtoupper($buf) . "[$phase]");
echo "inner text\n";
ob_start();
echo "nested ";
echo ob_get_level();
$n = ob_get_contents();
ob_end_flush();
echo " len=", ob_get_length(), "\n";
ob_end_flush();
ob_start(function ($b) { return str_replace('a', '4', $b); });
echo "banana\n";
ob_flush();
echo "papaya\n";
$x = ob_get_flush();
echo "x=", json_encode($x), "\n";
ob_start(null, 4);
echo "ab"; echo "cdef"; echo "g";
ob_end_clean();
echo "\n";
var_dump(@ob_end_clean(), ob_get_contents(), ob_get_level());
ob_start(); echo "discard"; ob_clean(); echo "keep"; ob_end_flush(); echo "\n";
ob_start(fn ($s) => strrev($s)); echo "olleh"; ob_end_flush(); echo "\n";
print_r(ob_list_handlers());
ob_start(); ob_start(fn ($s) => $s); print_r(ob_list_handlers()); ob_end_clean(); ob_end_clean();
// misc: sscanf, array_multisort, iterator_*, get_class_vars, preg_last_error, iconv, opendir
var_dump(sscanf("age: 25 name: Bob", "age: %d name: %s"));
$n = sscanf("12 apples and 3.5 kg", "%d %s and %f %s", $a, $b, $c, $d);
var_dump($n, $a, $b, $c, $d);
var_dump(sscanf("2024-01-15", "%4d-%2d-%2d"));
var_dump(sscanf("#ff8800", "#%2x%2x%2x"));
var_dump(sscanf("hello", "%d"));
var_dump(sscanf("", "%d"));
var_dump(sscanf("abc123", "%[a-z]%d"));
var_dump(sscanf("x", "%c"));

$data = [3, 1, 2]; $other = ['c', 'a', 'b'];
array_multisort($data, $other);
print_r($data); print_r($other);
$d1 = [10, 100, 100, 0]; $d2 = [1, 3, 2, 4];
array_multisort($d1, SORT_DESC, $d2, SORT_ASC);
print_r($d1); print_r($d2);
$ar = ['b' => 2, 'a' => 1, 3 => 0, 9 => 5];
array_multisort($ar);
print_r($ar);
$s = ["10", "9", "2", "1"];
array_multisort($s, SORT_STRING);
print_r($s);
$vol = [67, 86, 85, 98, 86, 67]; $ed = [2, 1, 6, 2, 6, 7];
array_multisort($vol, SORT_DESC, $ed, SORT_ASC);
print_r($vol); print_r($ed);

function gen() { yield 'a' => 1; yield 'b' => 2; yield 'a' => 3; }
var_dump(iterator_to_array(gen()), iterator_to_array(gen(), false), iterator_count(gen()));
class AI implements Iterator { private $i = 0; function __construct(private array $a) {} function current(): mixed { return $this->a[$this->i]; } function key(): mixed { return $this->i; } function next(): void { $this->i++; } function rewind(): void { $this->i = 0; } function valid(): bool { return $this->i < count($this->a); } }
$it = new AI([1, 2, 3]);
var_dump(iterator_count($it));
var_dump(iterator_apply($it, function () use ($it) { echo $it->current(), "\n"; return true; }));
var_dump(iterator_apply($it, function ($x) { echo "x=$x\n"; return false; }, [7]));

class P { public $a = 1; public $b; protected $c = 3; private $d = 4; public static $s = 'st'; public int $t; public array $u = [1]; }
var_dump(get_class_vars('P'));
try { get_class_vars('Nope'); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
echo preg_last_error(), " ", preg_last_error_msg(), "\n";
@preg_match('/(/', 'x');
echo preg_last_error(), " ", preg_last_error_msg(), "\n";
preg_match('/a/', 'a');
echo preg_last_error(), " ", preg_last_error_msg(), "\n";
var_dump(preg_match('/./u', "\xff"));
echo preg_last_error(), " ", preg_last_error_msg(), "\n";

var_dump(bin2hex(iconv('UTF-8', 'ISO-8859-1', "caf\u{e9}")));
var_dump(iconv('ISO-8859-1', 'UTF-8', "caf\xe9"));
var_dump(iconv('UTF-8', 'ASCII//IGNORE', "caf\u{e9}"));
var_dump(iconv_strlen("h\u{e9}llo"), iconv_substr("h\u{e9}llo w", 1, 3), iconv_strpos("h\u{e9}llo", "l"), iconv_strrpos("h\u{e9}llo", "l"));
var_dump(bin2hex(iconv('UTF-8', 'UTF-16BE', "A\u{20ac}")));
var_dump(bin2hex(iconv('UTF-8', 'Windows-1252', "\u{20ac}5")));
$dir = sys_get_temp_dir() . '/phpn_dirtest_' . getmypid();
@mkdir($dir); touch("$dir/b.txt"); touch("$dir/a.txt");
$h = opendir($dir);
var_dump(is_resource($h), get_resource_type($h));
$names = []; while (($f = readdir($h)) !== false) $names[] = $f;
sort($names); print_r($names);
rewinddir($h); var_dump(readdir($h) !== false);
closedir($h);
print_r(scandir($dir));
unlink("$dir/a.txt"); unlink("$dir/b.txt"); rmdir($dir);
var_dump(@opendir('/nonexistent/zz'));
var_dump(sscanf("", "%d", $x), sscanf("  ", "%d %d"), sscanf("5", "%d %d"), sscanf("5", "%d %d", $a, $b), sscanf("a", "b%d"), sscanf("", "%s"));
var_dump($a, $b);
var_dump(sscanf("id=42;", "id=%d;%n"));
var_dump(sscanf("-17 0x1A 017", "%d %x %o"), sscanf("010 0x10", "%i %i"));
var_dump(sscanf("abc def", "%*s %s"), sscanf("12345", "%2d%3d"));
var_dump(sscanf("a,b", "%[^,],%s"));
// error handlers
function handler($no, $str, $file, $line) { echo "handled [$no] $str at line ", ($line > 0 ? 'L' : '?'), "\n"; return true; }
$old = set_error_handler('handler');
var_dump($old);
trigger_error("custom notice");
trigger_error("custom warning", E_USER_WARNING);
user_error("dep", E_USER_DEPRECATED);
echo intdiv(10, 3), "\n";
$arr = [];
$r = @trigger_error("silenced", E_USER_NOTICE);
var_dump($r);
set_error_handler(function ($no, $str) { echo "only warnings: $str\n"; return true; }, E_USER_WARNING);
trigger_error("w2", E_USER_WARNING);
trigger_error("n2 goes to previous? no: default", E_USER_NOTICE);
restore_error_handler();
trigger_error("back to first", E_USER_NOTICE);
restore_error_handler();
set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str, 0, $no, $file, $line); });
try { trigger_error("boom", E_USER_WARNING); } catch (ErrorException $e) { echo get_class($e), ': ', $e->getMessage(), ' sev=', $e->getSeverity(), "\n"; }
try { $f = fopen('/nonexistent/dir/file', 'r'); } catch (ErrorException $e) { echo "caught: ", $e->getMessage(), ' sev=', $e->getSeverity(), "\n"; }
set_error_handler(fn () => false);
trigger_error("falls through", E_USER_NOTICE);
echo "after\n";
set_error_handler(null);
error_reporting(E_ALL);
echo error_reporting(), "\n";
$old = error_reporting(E_ALL & ~E_NOTICE);
echo $old, ' ', error_reporting(), "\n";
set_error_handler(function ($no) { echo "in handler error_reporting=", error_reporting(), "\n"; return true; });
@trigger_error("x", E_USER_WARNING);
trigger_error("y", E_USER_WARNING);
restore_error_handler();
error_reporting(E_ALL);
ini_set('display_errors', '1');
var_dump(ini_get('display_errors'), ini_set('display_errors', '0'), ini_get('display_errors'), ini_get('nonexistent.setting'));
ini_set('display_errors', '1');
$e = new ErrorException('msg', 3, E_WARNING, 'file.php', 7);
echo $e->getFile(), ':', $e->getLine(), ' ', $e->getCode(), ' ', $e->getSeverity(), "\n";
register_shutdown_function(function ($a, $b) { echo "shutdown $a $b\n"; }, 1, 2);
register_shutdown_function(function () { echo "second shutdown, level=", ob_get_level(), "\n"; });
set_exception_handler(function (Throwable $t) { echo "uncaught handler: ", get_class($t), ' ', $t->getMessage(), "\n"; });
ob_start();
echo "buffered at exit\n";
throw new RuntimeException("final");
