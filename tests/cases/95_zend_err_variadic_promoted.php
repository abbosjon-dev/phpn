<?php
// phpn-test: compile-error
class A {
    public function __construct(public int ...$xs) {}
}
