<?php
// SplDoublyLinkedList/SplStack/SplQueue, heaps, SplPriorityQueue, SplFixedArray, SPL iterators,
// SplFileInfo/SplFileObject/SplTempFileObject

$dir = sys_get_temp_dir() . '/phpn_spl_' . getmypid();
@mkdir($dir);
$f = "$dir/a.csv";
file_put_contents($f, "name,age\nAlice,30\n\nBob,\"2\n5\"\nCarol,41");
$o = new SplFileObject($f);
foreach ($o as $k => $line) {
    echo $k, ': ', json_encode($line), "\n";
}
$o->setFlags(SplFileObject::READ_CSV | SplFileObject::READ_AHEAD | SplFileObject::SKIP_EMPTY);
foreach ($o as $k => $row) {
    echo $k, ': ', json_encode($row), "\n";
}
$o->setFlags(SplFileObject::READ_CSV);
foreach ($o as $k => $row) {
    echo $k, ': ', json_encode($row), "\n";
}
$o->setFlags(SplFileObject::DROP_NEW_LINE | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD);
foreach ($o as $k => $row) {
    echo $k, ': ', json_encode($row), "\n";
}
$o->rewind();
echo json_encode($o->fgets()), json_encode($o->fgets()), $o->key(), "\n";
$o->seek(3);
echo $o->key(), ' ', json_encode($o->current()), "\n";
echo $o->getFilename(), ' ', $o->getExtension(), ' ', $o->getSize(), ' ', $o->isFile() ? 'file' : 'nofile', ' ', basename($o->getPath()) === basename($dir) ? 'path ok' : 'path?', "\n";
$t = new SplTempFileObject();
$t->fputcsv(['x', 'y z', 'q"r']);
$t->fwrite("plain\n");
$t->rewind();
foreach ($t as $l) {
    echo json_encode($l), "\n";
}
echo $t->getFilename(), '|', $t->getPathname(), "\n";
$i = new SplFileInfo('/usr/lib/foo.tar.gz');
echo $i->getPath(), '|', $i->getFilename(), '|', $i->getExtension(), '|', $i->getBasename('.gz'), '|', $i, "\n";
$i2 = new SplFileInfo('noslash');
echo $i2->getPath(), '|', $i2->getFilename(), "\n";
// a directory of its own: $o still has a.csv open, which Windows does not let unlink() remove
$ld = "$dir/list";
mkdir($ld);
file_put_contents("$ld/b.txt", 'b');
mkdir("$ld/sub");
file_put_contents("$ld/sub/c.txt", 'c');
$names = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ld, FilesystemIterator::SKIP_DOTS)) as $p => $info) {
    $names[] = substr($p, strlen($ld)) . ':' . $info->getFilename();
}
sort($names);
echo implode(' ', $names), "\n";
$names = [];
foreach (new FilesystemIterator($ld) as $p => $info) {
    $names[] = basename($p);
}
sort($names);
echo implode(' ', $names), "\n";
unlink("$ld/sub/c.txt");
rmdir("$ld/sub");
unlink("$ld/b.txt");
rmdir($ld);
$o = null;
@unlink($f);
@rmdir($dir);

// data structures
$s = new SplStack();
$s->push(1);
$s->push(2);
$s[] = 3;
echo $s->pop(), $s->top(), count($s), "\n";
foreach ($s as $k => $v) {
    echo "$k=$v ";
}
echo "\n";
$q = new SplQueue();
$q->enqueue('a');
$q->enqueue('b');
$q->push('c');
echo $q->dequeue(), count($q), $q[0], "\n";
foreach ($q as $v) {
    echo $v;
}
echo "\n";
$l = new SplDoublyLinkedList();
foreach ([5, 6, 7] as $v) {
    $l->push($v);
}
$l->add(1, 9);
$l->unshift(0);
echo implode(",", iterator_to_array($l)), " ", $l->bottom(), $l->top(), "\n";
$l->setIteratorMode(SplDoublyLinkedList::IT_MODE_LIFO | SplDoublyLinkedList::IT_MODE_DELETE);
foreach ($l as $v) {
    echo $v;
}
echo ' ', count($l), "\n";
$h = new SplMinHeap();
foreach ([5, 1, 8, 3, 1] as $v) {
    $h->insert($v);
}
echo $h->top(), ' ', count($h), ': ';
foreach ($h as $v) {
    echo $v, ' ';
}
echo count($h), "\n";
$h = new SplMaxHeap();
foreach ([[2, 'b'], [9, 'z'], [4, 'd']] as $v) {
    $h->insert($v);
}
while (!$h->isEmpty()) {
    echo $h->extract()[1];
}
echo "\n";
class TaskHeap extends SplHeap
{
    protected function compare($a, $b): int
    {
        return strlen($a) - strlen($b);
    }
}
$th = new TaskHeap();
foreach (['aaa', 'a', 'aaaa', 'aa'] as $v) {
    $th->insert($v);
}
echo implode(',', iterator_to_array($th, false)), "\n";
$pq = new SplPriorityQueue();
$pq->insert('lo', 1);
$pq->insert('hi', 10);
$pq->insert('mid', 5);
$pq->insert('mid2', 5);
echo count($pq), ' ', $pq->top(), "\n";
$pq->setExtractFlags(SplPriorityQueue::EXTR_BOTH);
print_r($pq->extract());
$pq->setExtractFlags(SplPriorityQueue::EXTR_DATA);
while ($pq->valid()) {
    echo $pq->extract(), ' ';
}
echo "\n";
$fa = new SplFixedArray(3);
$fa[0] = 'x';
$fa[2] = 'z';
echo $fa->getSize(), ' ', json_encode($fa->toArray()), ' ', isset($fa[1]) ? 'set' : 'unset', "\n";
try {
    $fa[3] = 1;
} catch (RuntimeException $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
$fa->setSize(4);
foreach ($fa as $i => $v) {
    echo $i, '=', var_export($v, true), ' ';
}
echo "\n";
echo json_encode(SplFixedArray::fromArray([1 => 'a', 3 => 'b'])->toArray()), "\n";
// iterators
$it = new CallbackFilterIterator(new ArrayIterator(range(1, 10)), fn ($v) => $v % 3 === 0);
echo implode(',', iterator_to_array($it, false)), "\n";
echo implode(',', iterator_to_array(new LimitIterator(new ArrayIterator(range(1, 10)), 2, 3), false)), "\n";
$ap = new AppendIterator();
$ap->append(new ArrayIterator([1, 2]));
$ap->append(new ArrayIterator([]));
$ap->append(new ArrayIterator([3]));
echo implode(',', iterator_to_array($ap, false)), "\n";
$n = 0;
foreach (new InfiniteIterator(new ArrayIterator(['a', 'b'])) as $v) {
    echo $v;
    if (++$n >= 5) {
        break;
    }
}
echo "\n";
$tree = ['a' => 1, 'b' => ['c' => 2, 'd' => ['e' => 3]], 'f' => 4];
foreach ([RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CHILD_FIRST] as $mode) {
    $rii = new RecursiveIteratorIterator(new RecursiveArrayIterator($tree), $mode);
    foreach ($rii as $k => $v) {
        echo $k, '@', $rii->getDepth(), '=', is_array($v) ? 'arr' : $v, ' ';
    }
    echo "\n";
}
$ci = new CachingIterator(new ArrayIterator(['x', 'y', 'z']));
foreach ($ci as $v) {
    echo $v, $ci->hasNext() ? ',' : "\n";
}
$mi = new MultipleIterator(MultipleIterator::MIT_KEYS_ASSOC);
$mi->attachIterator(new ArrayIterator([1, 2, 3]), 'n');
$mi->attachIterator(new ArrayIterator(['a', 'b', 'c']), 'l');
foreach ($mi as $vals) {
    echo json_encode($vals);
}
echo "\n";
class OddFilter extends FilterIterator
{
    public function accept(): bool
    {
        return $this->current() % 2 === 1;
    }
}
echo implode(',', iterator_to_array(new OddFilter(new ArrayIterator([1, 2, 3, 4, 5])), false)), "\n";
