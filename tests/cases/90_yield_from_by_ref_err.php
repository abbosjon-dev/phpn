<?php
// phpn-test: compile-error
function &gen()
{
    $x = 1;
    yield $x;
    yield from [1, 2];
}
