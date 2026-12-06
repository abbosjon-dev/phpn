<?php
$p = '/a/b/c/d/e';
echo dirname($p, 3), "\n";
$n = 3; echo dirname($p, $n), "\n";
foreach (['/', '.', 'a', '/a', 'a/b/', '//a//b//', '/a/b/c'] as $x) foreach ([1,2,5] as $l) echo "$x $l => ", dirname($x, $l), "\n";
try { dirname('/a', 0); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
