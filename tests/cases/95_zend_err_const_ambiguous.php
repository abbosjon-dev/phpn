<?php
// phpn-test: compile-error
interface I { const C = 1; }
class P implements I { const C = 2; }
class Q extends P implements I {}
