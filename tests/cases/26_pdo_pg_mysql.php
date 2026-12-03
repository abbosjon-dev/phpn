<?php
// phpn-test: native-only (PostgreSQL va MySQL serverlari: phpn/phpn@127.0.0.1, baza phpn_test)
// Server bo'lmasa ikkala tomonda ham bir xil "o'tkazildi" chiqadi.

$dsns = [
    'pgsql:host=127.0.0.1;port=5432;dbname=phpn_test',
    'mysql:host=127.0.0.1;port=3306;dbname=phpn_test;charset=utf8mb4',
];

foreach ($dsns as $dsn) {
    $drv = substr($dsn, 0, strpos($dsn, ':'));
    try {
        $db = new PDO($dsn, 'phpn', 'phpn', [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    } catch (PDOException $e) {
        echo "$drv: server yo'q, o'tkazildi\n";
        continue;
    }
    echo "== ", $db->getAttribute(PDO::ATTR_DRIVER_NAME), "\n";
    $pg = $drv === 'pgsql';
    $db->exec('DROP TABLE IF EXISTS kitob');
    $db->exec($pg
        ? 'CREATE TABLE kitob (id SERIAL PRIMARY KEY, nom VARCHAR(100) NOT NULL UNIQUE, yil INT, narx NUMERIC(8,2), bor BOOLEAN DEFAULT TRUE)'
        : 'CREATE TABLE kitob (id INT AUTO_INCREMENT PRIMARY KEY, nom VARCHAR(100) NOT NULL UNIQUE, yil INT, narx DECIMAL(8,2), bor BOOLEAN DEFAULT TRUE)');

    // nomli parametrlar va qayta ishlatiladigan so'rov
    $ins = $db->prepare('INSERT INTO kitob (nom, yil, narx) VALUES (:nom, :yil, :narx)');
    foreach ([['O\'tkan kunlar', 1926, '45000.00'], ['Kecha va kunduz', 1936, '38000.50'], ['Sariq devni minib', 1968, null]] as [$n, $y, $p]) {
        $ins->execute(['nom' => $n, ':yil' => $y, 'narx' => $p]);
        echo 'id=', $db->lastInsertId($pg ? 'kitob_id_seq' : null), ' rows=', $ins->rowCount(), "\n";
    }

    // bindValue turlari va ? belgilari; satr ichidagi "?" va ":x" parametr emas
    $st = $db->prepare("SELECT nom, yil, '?:x' AS belgi FROM kitob WHERE yil > ? AND nom <> ? ORDER BY yil");
    $st->bindValue(1, 1930, PDO::PARAM_INT);
    $st->bindValue(2, 'yo\'q');
    $st->execute();
    var_dump($st->fetchAll());

    // fetch rejimlari
    var_dump($db->query('SELECT nom, yil FROM kitob ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR));
    var_dump($db->query('SELECT yil FROM kitob ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    $o = $db->query('SELECT id, nom FROM kitob ORDER BY id LIMIT 1')->fetch(PDO::FETCH_OBJ);
    echo $o->id, ' ', $o->nom, "\n";
    var_dump($db->query('SELECT COUNT(*) AS n, SUM(yil) AS s, MAX(narx) AS m FROM kitob')->fetch());
    foreach ($db->query('SELECT nom FROM kitob ORDER BY nom DESC', PDO::FETCH_NUM) as $i => $row) {
        echo "$i: $row[0]\n";
    }

    // UPDATE / DELETE va rowCount
    var_dump($db->exec('UPDATE kitob SET narx = 50000 WHERE narx IS NULL'));
    $up = $db->prepare('UPDATE kitob SET yil = yil + 1 WHERE yil < :y');
    $up->execute(['y' => 1950]);
    var_dump($up->rowCount());

    // tranzaksiyalar
    $db->beginTransaction();
    $db->exec("INSERT INTO kitob (nom, yil) VALUES ('Vaqtinchalik', 2000)");
    var_dump($db->inTransaction());
    $db->rollBack();
    var_dump($db->query("SELECT COUNT(*) FROM kitob WHERE nom = 'Vaqtinchalik'")->fetchColumn());
    $db->beginTransaction();
    $db->exec("INSERT INTO kitob (nom, yil) VALUES ('Doimiy', 2001)");
    $db->commit();
    var_dump($db->query("SELECT yil FROM kitob WHERE nom = 'Doimiy'")->fetchColumn());

    // xatolar: unique buzilishi (exception), SILENT rejim va errorInfo
    try {
        $ins->execute(['nom' => 'Doimiy', 'yil' => 1, 'narx' => 1]);
    } catch (PDOException $e) {
        echo get_class($e), ' ', $e->getCode(), ' ', $e->errorInfo[0], "\n";
    }
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
    var_dump($db->exec('SELEC 1'));
    echo $db->errorCode(), ' ', $db->errorInfo()[0], "\n";
    var_dump($db->query('SELECT 1 AS bir')->fetchColumn(), $db->errorCode());
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // xavfsiz qochirish (SQL injection urinishi)
    $yomon = "x' OR '1'='1";
    $st = $db->prepare('SELECT COUNT(*) FROM kitob WHERE nom = ?');
    $st->execute([$yomon]);
    var_dump($st->fetchColumn());
    var_dump($db->query('SELECT COUNT(*) FROM kitob WHERE nom = ' . $db->quote($yomon))->fetchColumn());

    // NULL va unicode
    $st = $db->prepare('SELECT ? AS a, ? AS b');
    $st->execute([null, 'Salom, dunyo — ўзбек']);
    var_dump($st->fetch());
    if ($pg) {
        var_dump($db->query("SELECT '5'::int + 1 AS n, true AS t, 1.5::float8 AS f")->fetch());
    }
    $db->exec('DROP TABLE kitob');
}
