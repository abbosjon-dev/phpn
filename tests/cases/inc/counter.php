<?php
$counter = ($counter ?? 0) + 1;
if ($counter > 2) {
    return "stopped";
}
echo "counter=$counter\n";
