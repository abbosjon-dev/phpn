<?php
// phpn-test: compile-error
class Store
{
    public function __get($name) { return null; }
    public function __set($name) {}
}

echo "never\n";
