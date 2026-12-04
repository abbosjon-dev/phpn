<?php
// phpn-test: native-only (PostgreSQL and MySQL servers: phpn/phpn@127.0.0.1, database phpn_test)
// Without a server both sides print the same "skipped" line.

$dsns = [
    'pgsql:host=127.0.0.1;port=5432;dbname=phpn_test',
    'mysql:host=127.0.0.1;port=3306;dbname=phpn_test;charset=utf8mb4',
];

foreach ($dsns as $dsn) {
    $drv = substr($dsn, 0, strpos($dsn, ':'));
    try {
        $db = new PDO($dsn, 'phpn', 'phpn', [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    } catch (PDOException $e) {
        echo "$drv: no server, skipped\n";
        continue;
    }
    echo "== ", $db->getAttribute(PDO::ATTR_DRIVER_NAME), "\n";
    $pg = $drv === 'pgsql';
    $db->exec('DROP TABLE IF EXISTS book');
    $db->exec($pg
        ? 'CREATE TABLE book (id SERIAL PRIMARY KEY, title VARCHAR(100) NOT NULL UNIQUE, year INT, price NUMERIC(8,2), available BOOLEAN DEFAULT TRUE)'
        : 'CREATE TABLE book (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(100) NOT NULL UNIQUE, year INT, price DECIMAL(8,2), available BOOLEAN DEFAULT TRUE)');

    // named parameters and a reused statement
    $ins = $db->prepare('INSERT INTO book (title, year, price) VALUES (:title, :year, :price)');
    foreach ([['The Hunter\'s Moon', 1926, '45000.00'], ['Night and Day', 1936, '38000.50'], ['Riding the Yellow Giant', 1968, null]] as [$n, $y, $p]) {
        $ins->execute(['title' => $n, ':year' => $y, 'price' => $p]);
        echo 'id=', $db->lastInsertId($pg ? 'book_id_seq' : null), ' rows=', $ins->rowCount(), "\n";
    }

    // bindValue types and ? placeholders; "?" and ":x" inside a string literal are not parameters
    $st = $db->prepare("SELECT title, year, '?:x' AS marker FROM book WHERE year > ? AND title <> ? ORDER BY year");
    $st->bindValue(1, 1930, PDO::PARAM_INT);
    $st->bindValue(2, 'n\'one');
    $st->execute();
    var_dump($st->fetchAll());

    // fetch modes
    var_dump($db->query('SELECT title, year FROM book ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR));
    var_dump($db->query('SELECT year FROM book ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    $o = $db->query('SELECT id, title FROM book ORDER BY id LIMIT 1')->fetch(PDO::FETCH_OBJ);
    echo $o->id, ' ', $o->title, "\n";
    var_dump($db->query('SELECT COUNT(*) AS n, SUM(year) AS s, MAX(price) AS m FROM book')->fetch());
    foreach ($db->query('SELECT title FROM book ORDER BY title DESC', PDO::FETCH_NUM) as $i => $row) {
        echo "$i: $row[0]\n";
    }

    // UPDATE / DELETE and rowCount
    var_dump($db->exec('UPDATE book SET price = 50000 WHERE price IS NULL'));
    $up = $db->prepare('UPDATE book SET year = year + 1 WHERE year < :y');
    $up->execute(['y' => 1950]);
    var_dump($up->rowCount());

    // transactions
    $db->beginTransaction();
    $db->exec("INSERT INTO book (title, year) VALUES ('Temporary', 2000)");
    var_dump($db->inTransaction());
    $db->rollBack();
    var_dump($db->query("SELECT COUNT(*) FROM book WHERE title = 'Temporary'")->fetchColumn());
    $db->beginTransaction();
    $db->exec("INSERT INTO book (title, year) VALUES ('Permanent', 2001)");
    $db->commit();
    var_dump($db->query("SELECT year FROM book WHERE title = 'Permanent'")->fetchColumn());

    // errors: unique violation (exception), SILENT mode and errorInfo
    try {
        $ins->execute(['title' => 'Permanent', 'year' => 1, 'price' => 1]);
    } catch (PDOException $e) {
        echo get_class($e), ' ', $e->getCode(), ' ', $e->errorInfo[0], "\n";
    }
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
    var_dump($db->exec('SELEC 1'));
    echo $db->errorCode(), ' ', $db->errorInfo()[0], "\n";
    var_dump($db->query('SELECT 1 AS one')->fetchColumn(), $db->errorCode());
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // safe escaping (SQL injection attempt)
    $evil = "x' OR '1'='1";
    $st = $db->prepare('SELECT COUNT(*) FROM book WHERE title = ?');
    $st->execute([$evil]);
    var_dump($st->fetchColumn());
    var_dump($db->query('SELECT COUNT(*) FROM book WHERE title = ' . $db->quote($evil))->fetchColumn());

    // NULL and unicode
    $st = $db->prepare('SELECT ? AS a, ? AS b');
    $st->execute([null, 'Hello, world — ünicode ✓']);
    var_dump($st->fetch());
    if ($pg) {
        var_dump($db->query("SELECT '5'::int + 1 AS n, true AS t, 1.5::float8 AS f")->fetch());
    }
    $db->exec('DROP TABLE book');
}
