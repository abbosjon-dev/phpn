<?php
echo 'a=', $a, ' b=', json_encode($b), ' c=', var_export($c, true), ' isset(c)=', var_export(isset($c), true), "\n";
$made = $a + array_sum($b);
$a = 'changed';
return compact('made');
