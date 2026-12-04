<?php
echo "started\n";
function divide($a, $b) { return intdiv($a, $b); }
echo divide(10, 3), "\n";
echo divide(1, 0), "\n";
echo "this is not printed\n";
