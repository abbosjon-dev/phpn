<?php
// phpn-test: compile-error
class Text
{
    public function __toString(): int { return 1; }
}
