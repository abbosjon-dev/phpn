<?php
namespace App\Svc;

class Repo {
    public function find(int $id): array {
        if ($id < 0) throw new \InvalidArgumentException("Manfiy id: $id");
        return ['id' => $id];
    }
}

function load(Repo $r, int $id) {
    try {
        return $r->find($id);
    } catch (\InvalidArgumentException $e) {
        throw new \RuntimeException("Yuklab bo'lmadi", 5, $e);
    }
}

function gen() { yield 1; throw new \LogicException("gen ichida"); }

try { foreach (gen() as $v) echo $v, "\n"; } catch (\Exception $e) { echo get_class($e), "\n", $e->getTraceAsString(), "\n"; }
$e = new \Exception("tepa");
var_dump(count($e->getTrace()));
echo $e, "\n---\n";
$f = fn($x) => load(new Repo, $x);
echo json_encode(array_map(fn($fr) => $fr['function'], (function() { return (new \Exception)->getTrace(); })())), "\n";
$f(-3);
