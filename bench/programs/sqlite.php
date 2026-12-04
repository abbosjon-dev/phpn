<?php
// PDO + SQLite (in-memory): prepared inserts in a transaction, aggregate queries
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, cat INTEGER, price REAL)');
$db->beginTransaction();
$ins = $db->prepare('INSERT INTO items (name, cat, price) VALUES (?, ?, ?)');
for ($i = 0; $i < 100000; $i++) {
    $ins->execute(["item$i", $i % 50, ($i % 1000) / 10]);
}
$db->commit();
$sum = 0;
$q = $db->prepare('SELECT COUNT(*) AS n, SUM(price) AS s FROM items WHERE cat = ?');
for ($c = 0; $c < 50; $c++) {
    $q->execute([$c]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    $sum += (int)$row['n'] + (int)round((float)$row['s']);
}
$rows = 0;
$names = 0;
foreach ($db->query('SELECT id, name FROM items WHERE price > 50 ORDER BY id') as $r) {
    $rows++;
    $names += strlen($r['name']);
}
$one = $db->prepare('SELECT name FROM items WHERE id = ?');
for ($i = 1; $i <= 50000; $i++) {
    $one->execute([$i]);
    $names += strlen($one->fetchColumn());
}
echo "sqlite: sum=$sum rows=$rows names=$names\n";
