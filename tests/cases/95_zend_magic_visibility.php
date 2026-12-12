<?php
// a magic method that is not public: PHP's compile-time warning; a nullable __debugInfo(): a deprecation
$last = error_get_last();
echo $last['type'] ?? 0, ': ', $last['message'] ?? 'none', "\n";

class A
{
    public function __debugInfo(): ?array { return ['x' => 1]; }
    public function __call(string $n, array $a) { return $n; }
    private function __get($n) { return 1; }
}

var_dump(new A());
