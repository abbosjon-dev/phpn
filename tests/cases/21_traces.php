<?php
namespace App\Svc;

class Repo {
    public function find(int $id): array {
        if ($id < 0) throw new \InvalidArgumentException("Negative id: $id");
        return ['id' => $id];
    }
}

function load(Repo $r, int $id) {
    try {
        return $r->find($id);
    } catch (\InvalidArgumentException $e) {
        throw new \RuntimeException("Could not load", 5, $e);
    }
}

function gen() { yield 1; throw new \LogicException("inside gen"); }

try { foreach (gen() as $v) echo $v, "\n"; } catch (\Exception $e) { echo get_class($e), "\n", $e->getTraceAsString(), "\n"; }
$e = new \Exception("top");
var_dump(count($e->getTrace()));
echo $e, "\n---\n";
$f = fn($x) => load(new Repo, $x);
echo json_encode(array_map(fn($fr) => $fr['function'], (function() { return (new \Exception)->getTrace(); })())), "\n";
$f(-3);
