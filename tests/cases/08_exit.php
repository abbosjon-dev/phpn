<?php
echo "before\n";
function leave() { exit(3); }
if (count($argv) > 0) leave();
echo "after\n";
