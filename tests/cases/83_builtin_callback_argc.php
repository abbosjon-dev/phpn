<?php
foreach (['strlen', 'str_replace', 'array_map', 'max', 'implode', 'array_key_exists', 'in_array'] as $fn) {
    try { var_dump($fn()); } catch (ArgumentCountError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
    try { var_dump(call_user_func($fn)); } catch (ArgumentCountError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
    try { var_dump(call_user_func_array($fn, [1])); } catch (ArgumentCountError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; } catch (TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
}
try { var_dump(array_map('str_repeat', ['a', 'b'])); } catch (ArgumentCountError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { var_dump(array_map('strlen', ['a', 'bb'], [1, 2])); } catch (ArgumentCountError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { usort($x, 'strlen'); } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
$a = [3, 1]; try { usort($a, 'str_repeat'); var_dump($a); } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { var_dump(array_filter(['a', 'b'], 'str_contains')); } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
$f = 'strtoupper'; try { var_dump($f()); } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
$c = Closure::fromCallable('strrev'); try { var_dump($c()); } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
$c = strrev(...); try { var_dump($c()); } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { var_dump(array_reduce([1, 2], 'max')); } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { var_dump(array_walk($a, 'str_pad')); } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
