<?php
echo "oldin\n";
function chiq() { exit(3); }
if (count($argv) > 0) chiq();
echo "keyin\n";
