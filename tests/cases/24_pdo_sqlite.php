<?php
// SQLite: Android needs the static library built with tools/build-sqlite-android.sh
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE product (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, kind TEXT, price INTEGER, weight REAL, note TEXT)');

$ins = $db->prepare('INSERT INTO product (name, kind, price, weight, note) VALUES (:name, :kind, :price, :weight, :note)');
$data = [
    ['Apple', 'fruit', 12000, 1.5, null],
    ['Pear', 'fruit', 15000, 0.75, "sweet"],
    ['Carrot', 'vegetable', 6000, 2.0, null],
    ['Onion', 'vegetable', 5000, 1.25, "it's spicy"],
    ['Grape', 'fruit', 22000, 1.0, null],
];
$db->beginTransaction();
foreach ($data as [$name, $kind, $price, $weight, $note]) {
    $ins->execute([':name' => $name, 'kind' => $kind, 'price' => $price, 'weight' => $weight, 'note' => $note]);
}
var_dump($db->inTransaction());
$db->commit();
var_dump($db->lastInsertId(), $ins->rowCount());

// fetch modes
$s = $db->query('SELECT name, price FROM product ORDER BY price DESC LIMIT 2');
var_dump($s->fetchAll());
var_dump($db->query('SELECT name FROM product ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
var_dump($db->query('SELECT name, price FROM product ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR));
var_dump($db->query('SELECT kind, name FROM product ORDER BY id')->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_COLUMN));
var_dump($db->query('SELECT * FROM product WHERE id = 2')->fetch(PDO::FETCH_NUM));
$o = $db->query('SELECT name, weight, note FROM product WHERE id = 4')->fetch(PDO::FETCH_OBJ);
var_dump($o->name, $o->weight, $o->note);

// prepared statement, bindValue, iteration
$s = $db->prepare('SELECT name, price FROM product WHERE kind = ? AND price > ? ORDER BY price');
$s->bindValue(1, 'fruit');
$s->bindValue(2, '12000', PDO::PARAM_INT);
$s->execute();
foreach ($s as $i => $row) {
    echo "$i: {$row['name']} — {$row['price']}\n";
}
var_dump($db->query('SELECT COUNT(*), SUM(price), AVG(weight) FROM product')->fetch(PDO::FETCH_NUM));
var_dump($db->query('SELECT MAX(price) FROM product')->fetchColumn());

class Product
{
    public $id;
    public $name;
    public $price;
    public function discount(int $percent): int { return intdiv($this->price * (100 - $percent), 100); }
}
$s = $db->query('SELECT id, name, price FROM product WHERE id IN (1, 3)');
$s->setFetchMode(PDO::FETCH_CLASS, 'Product');
foreach ($s->fetchAll() as $m) {
    echo get_class($m), " {$m->name}: ", $m->discount(10), "\n";
}

// UPDATE/DELETE and rowCount
var_dump($db->exec("UPDATE product SET price = price + 1000 WHERE kind = 'fruit'"));
$d = $db->prepare('DELETE FROM product WHERE price < ?');
$d->execute([6000]);
var_dump($d->rowCount());

// rollback
$db->beginTransaction();
$db->exec("DELETE FROM product");
$db->rollBack();
var_dump((int)$db->query('SELECT COUNT(*) FROM product')->fetchColumn());

// errors
try {
    $db->exec("INSERT INTO product (name) VALUES (NULL)");
} catch (PDOException $e) {
    echo get_class($e), ' ', $e->getCode(), ': ', $e->getMessage(), "\n";
}
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
var_dump($db->query('SELECT * FROM missing'), $db->errorCode(), $db->errorInfo()[2]);
var_dump($db->quote("O'Brien"));

// file-backed database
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
    echo "driver: ", str_starts_with($e->getMessage(), 'could not find driver') ? 'missing' : $e->getMessage(), "\n";
}
