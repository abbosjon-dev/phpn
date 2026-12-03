<?php
// SQLite: Android uchun tools/build-sqlite-android.sh bilan yig'ilgan statik kutubxona kerak
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE mahsulot (id INTEGER PRIMARY KEY AUTOINCREMENT, nom TEXT NOT NULL, tur TEXT, narx INTEGER, vazn REAL, izoh TEXT)');

$ins = $db->prepare('INSERT INTO mahsulot (nom, tur, narx, vazn, izoh) VALUES (:nom, :tur, :narx, :vazn, :izoh)');
$data = [
    ['Olma', 'meva', 12000, 1.5, null],
    ['Nok', 'meva', 15000, 0.75, "shirin"],
    ['Sabzi', 'sabzavot', 6000, 2.0, null],
    ['Piyoz', 'sabzavot', 5000, 1.25, "o'tkir"],
    ['Uzum', 'meva', 22000, 1.0, null],
];
$db->beginTransaction();
foreach ($data as [$nom, $tur, $narx, $vazn, $izoh]) {
    $ins->execute([':nom' => $nom, 'tur' => $tur, 'narx' => $narx, 'vazn' => $vazn, 'izoh' => $izoh]);
}
var_dump($db->inTransaction());
$db->commit();
var_dump($db->lastInsertId(), $ins->rowCount());

// fetch rejimlari
$s = $db->query('SELECT nom, narx FROM mahsulot ORDER BY narx DESC LIMIT 2');
var_dump($s->fetchAll());
var_dump($db->query('SELECT nom FROM mahsulot ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
var_dump($db->query('SELECT nom, narx FROM mahsulot ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR));
var_dump($db->query('SELECT tur, nom FROM mahsulot ORDER BY id')->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_COLUMN));
var_dump($db->query('SELECT * FROM mahsulot WHERE id = 2')->fetch(PDO::FETCH_NUM));
$o = $db->query('SELECT nom, vazn, izoh FROM mahsulot WHERE id = 4')->fetch(PDO::FETCH_OBJ);
var_dump($o->nom, $o->vazn, $o->izoh);

// tayyorlangan so'rov, bindValue, iteratsiya
$s = $db->prepare('SELECT nom, narx FROM mahsulot WHERE tur = ? AND narx > ? ORDER BY narx');
$s->bindValue(1, 'meva');
$s->bindValue(2, '12000', PDO::PARAM_INT);
$s->execute();
foreach ($s as $i => $row) {
    echo "$i: {$row['nom']} — {$row['narx']}\n";
}
var_dump($db->query('SELECT COUNT(*), SUM(narx), AVG(vazn) FROM mahsulot')->fetch(PDO::FETCH_NUM));
var_dump($db->query('SELECT MAX(narx) FROM mahsulot')->fetchColumn());

class Mahsulot
{
    public $id;
    public $nom;
    public $narx;
    public function chegirma(int $foiz): int { return intdiv($this->narx * (100 - $foiz), 100); }
}
$s = $db->query('SELECT id, nom, narx FROM mahsulot WHERE id IN (1, 3)');
$s->setFetchMode(PDO::FETCH_CLASS, 'Mahsulot');
foreach ($s->fetchAll() as $m) {
    echo get_class($m), " {$m->nom}: ", $m->chegirma(10), "\n";
}

// UPDATE/DELETE va rowCount
var_dump($db->exec("UPDATE mahsulot SET narx = narx + 1000 WHERE tur = 'meva'"));
$d = $db->prepare('DELETE FROM mahsulot WHERE narx < ?');
$d->execute([6000]);
var_dump($d->rowCount());

// rollback
$db->beginTransaction();
$db->exec("DELETE FROM mahsulot");
$db->rollBack();
var_dump((int)$db->query('SELECT COUNT(*) FROM mahsulot')->fetchColumn());

// xatolar
try {
    $db->exec("INSERT INTO mahsulot (nom) VALUES (NULL)");
} catch (PDOException $e) {
    echo get_class($e), ' ', $e->getCode(), ': ', $e->getMessage(), "\n";
}
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
var_dump($db->query('SELECT * FROM yoq'), $db->errorCode(), $db->errorInfo()[2]);
var_dump($db->quote("Bo'ston"));

// fayldagi baza
$f = sys_get_temp_dir() . '/phpn_test_' . getmypid() . '.db';
$a = new PDO("sqlite:$f");
$a->exec('CREATE TABLE t (x)');
$a->exec('INSERT INTO t VALUES (42)');
$a = null;
$b = new PDO("sqlite:$f");
var_dump($b->query('SELECT x FROM t')->fetchColumn());
$b = null;
unlink($f);
try {
    new PDO('oracle:host=localhost');
} catch (PDOException $e) {
    echo "drayver: ", str_starts_with($e->getMessage(), 'could not find driver') ? 'yo\'q' : $e->getMessage(), "\n";
}
