<?php
// eval() of run-time code with PHP 8.4-8.6 syntax: the interpreter shares the compiler's parser.
// Expected output: produced with PHP 8.6.

$n = count($argv) + 1;
$code = 'class EvT' . $n . ' {
    public string $name { get => strtoupper($this->name); set => trim($value); }
    public string $v { get => "virtual"; }
    public private(set) int $c = 0;
    public function inc() { $this->c++; return $this; }
}
$o = new EvT' . $n . ';
$o->name = "  ann ";
echo $o->name, " ", $o->v, " ", $o->inc()->c, "\n";
try { $o->c = 5; } catch (Error $e) { echo $e->getMessage(), "\n"; }
print_r($o); echo "\n";
$p = clone($o, ["name" => "bob"]);
echo $p->name, "\n";
echo "abc" |> strrev(...) |> strtoupper(...), "\n";
$f = str_replace("a", ?, "banana");
echo $f("o"), "\n";
';
eval($code);
