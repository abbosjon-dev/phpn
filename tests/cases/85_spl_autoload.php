<?php
// spl_autoload_register() and friends: loaders run in order for class names only known at run time
class Known { }
$log = [];
$first = function (string $c) use (&$log) { $log[] = "first:$c"; echo "first($c)\n"; };
function second_loader(string $c) { echo "second($c)\n"; if ($c === 'Made') { class_alias('Known', 'Made'); } }
class Loader { public function load($c) { echo "method($c)\n"; } public static function sload($c) { echo "static($c)\n"; } }
var_dump(spl_autoload_register($first));
var_dump(spl_autoload_register('second_loader'));
$l = new Loader;
spl_autoload_register([$l, 'load']);
spl_autoload_register('Loader::sload', true, true);
var_dump(spl_autoload_register($first)); // duplicate
var_dump(count(spl_autoload_functions()));
var_dump(class_exists('Missing'));
var_dump(class_exists('Missing2', false));
var_dump(class_exists('Known'));
$n = 'Made';
$o = new $n;
var_dump(get_class($o));
var_dump(class_exists('Made'));
var_dump(spl_autoload_unregister([$l, 'load']));
var_dump(spl_autoload_unregister([$l, 'load']));
var_dump(interface_exists('IFoo'));
try { $x = 'Nothing'; new $x; } catch (Error $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
spl_autoload_call('Viacall');
var_dump($o instanceof $x);
var_dump(is_a($o, 'Unknown1'));
var_dump(is_subclass_of('Unknown2', 'Known'));
spl_autoload_register(function ($c) { throw new RuntimeException("cannot load $c"); });
try { class_exists('Boom'); } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
foreach (spl_autoload_functions() as $f) echo is_string($f) ? $f : (is_array($f) ? (is_object($f[0]) ? get_class($f[0]) : $f[0]) . '::' . $f[1] : get_class($f)), "\n";
var_dump(implode(',', $log));
try { spl_autoload_register('no_such_function'); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
var_dump(spl_autoload_extensions());
