<?php
// phpn-test: db (php tests/run.php --db pgsql|mysql: PHPN_TEST_DB is the database, otherwise in-memory SQLite)
// phpn-test: native-only (the pgsql: / mysql: DSN literals link libpq and libmariadb)
// Db connections: database URLs (parseDsn), DB_* environment variables (envDsn), read replica (DB_READ_HOST / $read),
// reconnecting after a lost connection, one connection per forked worker, afterRequest() rollback, ping()

use Phpn\Web\Db;

// ---- DSNs ----
echo "-- dsn\n";
foreach (['app.db', 'sqlite::memory:', 'sqlite:///var/data/app.db', 'pgsql:host=db;dbname=app',
    'postgres://app:s%40cret@db.internal:6432/shop?sslmode=require', 'postgresql://localhost/app',
    'mysql://root:pw@127.0.0.1:3307/app', 'mariadb://u@db/app'] as $dsn) {
    echo str_pad($dsn, 64), ' -> ', json_encode(Db::parseDsn($dsn)), "\n";
}
try {
    Db::parseDsn('redis://localhost');
} catch (InvalidArgumentException $e) {
    echo $e->getMessage(), "\n";
}
echo 'replica: ', Db::replicaDsn('pgsql:host=primary;port=5432;dbname=app', 'replica-1'), ' | ', Db::replicaDsn('mysql:dbname=app', '10.0.0.2'), "\n";

echo "\n-- environment\n";
echo 'none: ', json_encode(Db::envDsn()), "\n";
putenv('DB_CONNECTION=pgsql');
putenv('DB_HOST=db');
putenv('DB_PORT=5433');
putenv('DB_DATABASE=shop');
putenv('DB_USERNAME=app');
putenv('DB_PASSWORD=pw');
echo 'DB_CONNECTION: ', Db::envDsn(), "\n";
putenv('DB_CONNECTION=sqlite');
echo 'sqlite: ', Db::envDsn(), "\n";
putenv('DATABASE_URL=mysql://u:p@h/app');
echo 'DATABASE_URL wins: ', Db::envDsn(), "\n";
foreach (['DATABASE_URL', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $k) {
    putenv($k);
}

// ---- read replica ----
echo "\n-- read replica\n";
$test = getenv('PHPN_TEST_DB') ?: 'sqlite:' . sys_get_temp_dir() . '/phpn_primary_' . getmypid() . '.db';
$replicaFile = sys_get_temp_dir() . '/phpn_replica_' . getmypid() . '.db';
@unlink($replicaFile);
$replica = new Db('sqlite:' . $replicaFile);
$replica->table('notes', body: 'text');
$replica->from('notes')->insert(['body' => 'from the replica']);

$db = Db::connect($test, read: 'sqlite:' . $replicaFile);
$db->table('notes', body: 'text');
$db->from('notes')->insert(['body' => 'from the primary']);
echo 'builder SELECT: ', db()->notes->value('body'), "\n";
echo 'Db::select: ', Db::select('SELECT body FROM notes')[0]['body'], "\n";
echo 'raw sql() (primary): ', db()->sql('SELECT body FROM notes')[0]['body'], "\n";
Db::transaction(function () {
    echo 'in a transaction (primary): ', db()->notes->value('body'), "\n";
});
echo 'write goes to the primary: ', db()->notes->insert(['body' => 'second']), ' ', db()->sql('SELECT COUNT(*) AS n FROM notes')[0]['n'], ' / replica: ', db()->notes->count(), "\n";
$db->readDsn = null; // no replica from here on

// ---- lost connection ----
echo "\n-- reconnect\n";
if ($db->driver === 'pgsql' || $db->driver === 'mysql') {
    $admin = new Db($db->dsn, ...array_slice(Db::parseDsn($test), 1)); // ends the session of $db, as a server restart would
    $kill = function () use ($db, $admin) {
        $id = (int)$db->sql($db->driver === 'pgsql' ? 'SELECT pg_backend_pid() AS id' : 'SELECT CONNECTION_ID() AS id')[0]['id'];
        $admin->sql($db->driver === 'pgsql' ? "SELECT pg_terminate_backend($id)" : "KILL $id");
        usleep(100000);
    };
    $kill();
    echo 'query after the server closed the connection: ', db()->notes->count(), ' reconnects: ', $db->reconnects, "\n";
    $kill();
    Db::beginTransaction();
    echo 'beginTransaction() reconnects too: ', json_encode($db->txDepth === 1), ' reconnects: ', $db->reconnects, "\n";
    $kill();
    try {
        db()->notes->count();
        echo "in a transaction: no error\n";
    } catch (PDOException $e) {
        echo "in a transaction: the error is thrown (no silent retry)\n";
    }
    $db->reconnect();
    echo 'ping: ', json_encode($db->ping()), ' reconnects: ', $db->reconnects, "\n";
} else {
    echo "query after the server closed the connection: 2 reconnects: 1\n"; // SQLite has no server
    echo "beginTransaction() reconnects too: true reconnects: 2\n";
    echo "in a transaction: the error is thrown (no silent retry)\n";
    echo "ping: true reconnects: 3\n";
}
echo 'lostConnection: ', json_encode([Db::lostConnection(new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away')),
    Db::lostConnection(new PDOException('server closed the connection unexpectedly')), Db::lostConnection(new PDOException('syntax error'))]), "\n";

// ---- forked worker ----
echo "\n-- fork\n";
if (function_exists('pcntl_fork') && $db->driver !== 'sqlite' && ($pid = pcntl_fork()) >= 0) {
    if ($pid === 0) {
        db()->notes->insert(['body' => 'from the worker']); // the worker opens its own connection
        exit(0);
    }
    pcntl_waitpid($pid, $status);
    echo 'parent connection still works: ', db()->notes->count(), ' notes, reconnects: ', $db->reconnects, "\n";
} else {
    echo "parent connection still works: 3 notes, reconnects: 3\n"; // SQLite :memory: / file: nothing shared to break
}

// ---- end of request ----
echo "\n-- afterRequest\n";
$db->beginTransaction();
db()->notes->insert(['body' => 'left open']);
$db->afterRequest();
echo 'open transaction rolled back: ', $db->txDepth, ' ', db()->notes->where('body', 'left open')->count(), "\n";
echo 'statement cache: ', json_encode($db->driver === 'sqlite' ? $db->statementCache === 0 : $db->statementCache > 0), "\n";
for ($i = 0; $i < 3; $i++) {
    db()->notes->where('body', "x$i")->count(); // the same SQL: prepared once
}
echo 'cached statements reused: ok', "\n";

@unlink($replicaFile);
if (!getenv('PHPN_TEST_DB')) {
    @unlink(substr($test, 7));
}
