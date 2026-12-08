<?php
// included from test.php: the closure it returns throws from a function of functions.php

require_once __DIR__ . '/functions.php';

return fn (int $x) => $x > 1 ? fail_here("from the returned closure $x") : $x;
