<?php
// PHP 8.6: SplFileObject fgets()/next()/seek() no longer share a stale cached line; SplFixedArray bounds errors

$f = sys_get_temp_dir() . '/phpn_spl86_' . getmypid() . '.txt';
file_put_contents($f, "one\ntwo\nthree\n");
foreach ([0, SplFileObject::READ_AHEAD, SplFileObject::DROP_NEW_LINE, SplFileObject::READ_AHEAD | SplFileObject::DROP_NEW_LINE | SplFileObject::SKIP_EMPTY] as $flags) {
    echo "-- flags $flags\n";
    $o = new SplFileObject($f);
    $o->setFlags($flags);
    $o->rewind();
    echo json_encode($o->fgets()), ' ', $o->key(), ' ', json_encode($o->current()), ' ', $o->key(), "\n";
    $o->rewind();
    $o->next();
    echo $o->key(), ' ', json_encode($o->current()), "\n";
    $o->next();
    $o->next();
    $o->next();
    $o->next();
    echo $o->key(), ' ', json_encode($o->current()), ' ', json_encode($o->valid()), "\n";
    $o->seek(10);
    echo $o->key(), ' ', json_encode($o->current()), "\n";
    $o->seek(1);
    echo $o->key(), ' ', json_encode($o->fgets()), ' ', json_encode($o->fgets()), ' ', json_encode($o->fgets()), ' ', json_encode($o->eof()), "\n";
    $o = null;
}
$t = new SplTempFileObject();
$t->fwrite("a\nb\n");
$t->seek(10);
echo 'temp: ', $t->key(), "\n";
unlink($f);

$fa = new SplFixedArray(2);
foreach ([fn () => $fa[5], fn () => $fa[-1], function () use ($fa) { $fa[] = 1; }, function () use ($fa) { $fa[2] = 1; }] as $fn) {
    try {
        $fn();
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
