<?php
// phpn-test: compile-error
class A { function m() {} }
$a = new A;
$a->m() = 2;
