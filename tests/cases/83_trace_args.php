<?php
function thrower($x, $y = 2) { throw new RuntimeException("boom"); }
class K { function m($a) { thrower($a, [1, 2]); } static function s(...$r) { (new K)->m("str"); } }
try { K::s(1, 2.5, null, true); } catch (Exception $e) {
    echo $e->getTraceAsString(), "\n";
    foreach ($e->getTrace() as $f) { echo implode(',', array_keys($f)), "\n"; }
}
try { array_map(function ($v) { throw new LogicException("in map"); }, [1]); } catch (Exception $e) {
    echo $e->getTraceAsString(), "\n";
    print_r($e->getTrace());
}
function cmp($a, $b) { throw new Exception("cmp"); }
try { $arr = [3, 1]; usort($arr, 'cmp'); } catch (Exception $e) { echo $e->getTraceAsString(), "\n"; }
try { call_user_func('thrower', 5); } catch (Exception $e) { echo $e->getTraceAsString(), "\n"; }
try { call_user_func_array([new K, 'm'], ['q']); } catch (Exception $e) { echo $e->getTraceAsString(), "\n"; }
ini_set('zend.exception_ignore_args', '0');
try { K::s(1, 2.5, null, true, "a very long string indeed here", new K, [1]); } catch (Exception $e) {
    echo $e->getTraceAsString(), "\n";
    print_r(array_map(fn($f) => $f['args'] ?? 'none', $e->getTrace()));
}
try { array_map(function ($v) { throw new LogicException("in map"); }, [1]); } catch (Exception $e) {
    echo $e->getTraceAsString(), "\n";
}
echo $e, "\n";
