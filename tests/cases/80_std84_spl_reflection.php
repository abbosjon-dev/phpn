<?php
// SPL and Reflection methods added in PHP 8.4

namespace {
    class Home
    {
        public int $declared = 1;
    }

    echo "== SplObjectStorage::seek (8.4)\n";
    $s = new SplObjectStorage();
    $objs = [];
    foreach (['a', 'b', 'c'] as $n) {
        $o = new stdClass();
        $o->n = $n;
        $objs[] = $o;
        $s[$o] = strtoupper($n);
    }
    var_dump($s instanceof SeekableIterator);
    $s->seek(2);
    echo $s->key(), ' ', $s->current()->n, ' ', $s->getInfo(), "\n";
    $s->seek(0);
    echo $s->key(), ' ', $s->current()->n, "\n";
    foreach ([3, -1] as $p) {
        try {
            $s->seek($p);
        } catch (OutOfBoundsException $e) {
            echo $e->getMessage(), "\n";
        }
    }

    echo "== ReflectionProperty::isDynamic (8.4)\n";
    $h = new Home();
    $h->extra = 2;
    var_dump((new ReflectionProperty($h, 'declared'))->isDynamic(), (new ReflectionProperty($h, 'extra'))->isDynamic());
}
