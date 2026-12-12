<?php
// phpn-test: compile-error
class A
{
    public static $x;
}

class B extends A
{
    public $x;
}
