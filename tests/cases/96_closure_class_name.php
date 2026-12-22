<?php
$f = fn() => 1; $g = strlen(...); $o = new stdClass;
echo $f::class, " ", $g::class, " ", $o::class, "\n";
echo eval('$h = fn() => 2; return $h::class;'), "\n";
try { $x = 5; echo $x::class; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
