<?php
// phpn-test: compile-error
$rows = [[1, 2]];
foreach ($rows as [$a, $this]) {
    echo $a;
}
