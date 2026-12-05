<?php
// phpn schema builder (Laravel-style Blueprint) for migrations:
//
//   Schema::create('posts', function (Blueprint $t) {
//       $t->id();
//       $t->string('title', 200);
//       $t->text('body')->nullable();
//       $t->integer('views')->default(0);
//       $t->boolean('published')->default(false);
//       $t->foreignId('user_id')->constrained()->cascadeOnDelete();
//       $t->timestamps();
//       $t->softDeletes();
//       $t->index(['user_id', 'created_at']);
//   });
//   Schema::table('posts', function (Blueprint $t) { $t->string('slug')->default('')->unique(); $t->dropColumn('views'); });
//   Schema::dropIfExists('posts');   Schema::hasTable('posts');   Schema::hasColumn('posts', 'slug');
//   Schema::toSql('posts', fn (Blueprint $t) => ..., 'pgsql');   // the statements, without running them
//
// SQL is generated for sqlite, pgsql and mysql. Timestamps (timestamps(), softDeletes(), timestamp(), dateTime())
// are unix seconds, as Phpn\Model writes them: TIMESTAMP in SQLite, BIGINT in PostgreSQL / MySQL.

namespace Phpn;

use Phpn\Web\Db;

final class Schema
{
    /** connection the statements run on; null — the default one (db()). Phpn\Migrator sets it while a migration runs */
    public static ?Db $db = null;

    /** the connection Schema uses */
    public static function connection(): Db
    {
        return self::$db ?? Db::$default ?? \db();
    }

    /** creates a table: Schema::create('posts', function (Blueprint $t) { $t->id(); ... }) */
    public static function create(string $table, \Closure $callback): void
    {
        $bp = new Blueprint($table, true);
        $callback($bp);
        self::run($bp);
    }

    /** changes an existing table: new columns, indexes, dropColumn(), renameColumn() ... */
    public static function table(string $table, \Closure $callback): void
    {
        $bp = new Blueprint($table, false);
        $callback($bp);
        self::run($bp);
    }

    /** the SQL statements create() (or table() with $create = false) would run on $driver (sqlite | pgsql | mysql) */
    public static function toSql(string $table, \Closure $callback, string $driver = 'sqlite', bool $create = true): array
    {
        $bp = new Blueprint($table, $create);
        $callback($bp);
        return $bp->toSql($driver);
    }

    public static function drop(string $table): void
    {
        $db = self::connection();
        $db->exec('DROP TABLE ' . Blueprint::wrap($db->driver, $table));
        unset($db->types[$table]);
    }

    public static function dropIfExists(string $table): void
    {
        $db = self::connection();
        $db->exec('DROP TABLE IF EXISTS ' . Blueprint::wrap($db->driver, $table));
        unset($db->types[$table]);
    }

    public static function rename(string $from, string $to): void
    {
        $db = self::connection();
        $db->exec('ALTER TABLE ' . Blueprint::wrap($db->driver, $from) . ' RENAME TO ' . Blueprint::wrap($db->driver, $to));
        unset($db->types[$from], $db->types[$to]);
    }

    public static function hasTable(string $table): bool
    {
        $db = self::connection();
        $sql = match ($db->driver) {
            'pgsql' => 'SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?',
            'mysql' => 'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            default => "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?",
        };
        $st = $db->pdo->prepare($sql);
        $st->execute([$table]);
        return $st->fetch(\PDO::FETCH_ASSOC) !== false;
    }

    /** the tables of the database (sorted; SQLite internal tables are left out) */
    public static function getTableListing(): array
    {
        $db = self::connection();
        $sql = match ($db->driver) {
            'pgsql' => 'SELECT tablename AS name FROM pg_tables WHERE schemaname = current_schema()',
            'mysql' => 'SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = \'BASE TABLE\'',
            default => "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
        };
        $out = [];
        foreach ($db->pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[] = (string)($r['name'] ?? $r['NAME'] ?? '');
        }
        sort($out);
        return $out;
    }

    /** drops every table (foreign keys are not checked meanwhile) — phpn migrate:fresh */
    public static function dropAllTables(): void
    {
        $db = self::connection();
        $tables = self::getTableListing();
        if ($db->driver === 'sqlite') {
            $db->exec('PRAGMA foreign_keys = OFF');
        } elseif ($db->driver === 'mysql') {
            $db->exec('SET FOREIGN_KEY_CHECKS = 0');
        }
        try {
            foreach ($tables as $t) {
                $db->exec('DROP TABLE IF EXISTS ' . Blueprint::wrap($db->driver, $t) . ($db->driver === 'pgsql' ? ' CASCADE' : ''));
                unset($db->types[$t]);
            }
        } finally {
            if ($db->driver === 'sqlite') {
                $db->exec('PRAGMA foreign_keys = ON');
            } elseif ($db->driver === 'mysql') {
                $db->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
        }
    }

    /** column names of a table, in table order ([] when it does not exist) */
    public static function getColumnListing(string $table): array
    {
        return array_column(self::connection()->columnInfo($table), 'name');
    }

    public static function hasColumn(string $table, string $column): bool
    {
        return in_array(strtolower($column), array_map('strtolower', self::getColumnListing($table)), true);
    }

    /** every column exists */
    public static function hasColumns(string $table, array $columns): bool
    {
        $have = array_map('strtolower', self::getColumnListing($table));
        foreach ($columns as $c) {
            if (!in_array(strtolower($c), $have, true)) {
                return false;
            }
        }
        return true;
    }

    private static function run(Blueprint $bp): void
    {
        $db = self::connection();
        try {
            if ($db->driver === 'sqlite' && !$bp->creating && $bp->needsRebuild($db)) {
                self::rebuildSqlite($db, $bp);
                return;
            }
            if ($db->driver === 'mysql' && !$bp->creating) {
                self::dropForeignKeysOfDroppedColumns($db, $bp);
            }
            foreach ($bp->toSql($db->driver) as $sql) {
                $db->exec($sql);
            }
        } finally {
            unset($db->types[$bp->table]); // column types (used to cast values) are read again from the table
        }
    }

    /** MySQL refuses to drop a column a foreign key uses: its foreign keys are dropped first (PostgreSQL / SQLite rebuild do it themselves) */
    private static function dropForeignKeysOfDroppedColumns(Db $db, Blueprint $bp): void
    {
        $explicit = [];
        foreach ($bp->changes as [$op, $a]) {
            if ($op === 'dropForeign') {
                $explicit[$a] = true;
            }
        }
        foreach ($bp->changes as [$op, $col]) {
            if ($op !== 'dropColumn') {
                continue;
            }
            $st = $db->pdo->prepare('SELECT CONSTRAINT_NAME AS n FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL');
            $st->execute([$bp->table, $col]);
            foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                if (!isset($explicit[$r['n']])) {
                    $db->exec('ALTER TABLE ' . Blueprint::wrap('mysql', $bp->table) . ' DROP FOREIGN KEY ' . Blueprint::wrap('mysql', (string)$r['n']));
                    $explicit[$r['n']] = true;
                }
            }
        }
    }

    /**
     * SQLite cannot change a column, drop a foreign key, add one to an existing column or drop an indexed column with
     * ALTER TABLE: the table is copied into a new one with the changed definition (the steps the SQLite manual gives).
     * Foreign key checks must be off meanwhile (outside a transaction they are turned off here; migrations turn them off
     * before their transaction); afterwards PRAGMA foreign_key_check must find no broken reference.
     */
    private static function rebuildSqlite(Db $db, Blueprint $bp): void
    {
        $t = $bp->table;
        $q = fn (string $n) => Blueprint::wrap('sqlite', $n);
        $fkOn = (int)$db->pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;
        $toggled = false;
        if ($fkOn) {
            if ($db->txDepth > 0) {
                foreach (self::getTableListing() as $other) {
                    foreach ($db->pdo->query('PRAGMA foreign_key_list(' . $q($other) . ')')->fetchAll(\PDO::FETCH_ASSOC) as $fk) {
                        if ($other !== $t && $fk['table'] === $t) {
                            throw new \RuntimeException("SQLite: changing $t rebuilds it, which needs foreign key checks off — not possible inside a transaction while $other references it (migrations do this for you)");
                        }
                    }
                }
            } else {
                $db->exec('PRAGMA foreign_keys = OFF');
                $toggled = true;
            }
        }
        $own = $db->txDepth === 0;
        if ($own) {
            Db::beginTransaction($db);
        }
        try {
            // 1. what ALTER TABLE can do: dropIndex, new columns, renames
            foreach ($bp->changes as [$op, $a, $b]) {
                if ($op === 'dropIndex') {
                    $db->exec('DROP INDEX ' . $q($a));
                }
            }
            foreach ($bp->columns as $c) {
                if (!$c->change) {
                    $db->exec('ALTER TABLE ' . $q($t) . ' ADD COLUMN ' . $bp->columnDefinition('sqlite', $c)
                        . ($c->foreign !== null ? ' ' . $bp->referencesSql('sqlite', $c->foreign) : ''));
                }
            }
            foreach ($bp->changes as [$op, $a, $b]) {
                if ($op === 'renameColumn') {
                    $db->exec('ALTER TABLE ' . $q($t) . ' RENAME COLUMN ' . $q($a) . ' TO ' . $q($b));
                }
            }
            // 2. the new definition, from the current CREATE TABLE statement
            $st = $db->pdo->prepare("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?");
            $st->execute([$t]);
            $create = (string)$st->fetchColumn();
            $body = substr($create, strpos($create, '(') + 1, strrpos($create, ')') - strpos($create, '(') - 1);
            $cols = [];   // name -> definition
            $constraints = [];
            foreach (Blueprint::splitDefinitions($body) as $part) {
                if (preg_match('/^(CONSTRAINT|PRIMARY|FOREIGN|UNIQUE|CHECK)\b/i', $part)) {
                    $constraints[] = $part;
                } elseif (preg_match('/^("(?:[^"]|"")+"|`[^`]+`|\[[^\]]+\]|[\w]+)/', $part, $m)) {
                    $cols[trim($m[1], '"`[]')] = $part;
                }
            }
            $st = $db->pdo->prepare("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL");
            $st->execute([$t]);
            $indexes = $st->fetchAll(\PDO::FETCH_ASSOC);
            $mentions = fn (string $sql, string $col) => (bool)preg_match('/(["`\[]' . preg_quote($col, '/') . '["`\]]|\(\s*' . preg_quote($col, '/') . '\s*[,)])/i', $sql);
            foreach ($bp->columns as $c) {
                if ($c->change) {
                    if (!isset($cols[$c->name])) {
                        throw new \RuntimeException("change(): column {$t}.{$c->name} does not exist");
                    }
                    $def = $bp->columnDefinition('sqlite', $c);
                    if (preg_match('/\sREFERENCES\s.*$/is', $cols[$c->name], $m) && $c->foreign === null) {
                        $def .= ' ' . trim($m[0]); // keeps the column's foreign key
                    }
                    $cols[$c->name] = $def;
                }
            }
            foreach ($bp->changes as [$op, $a]) {
                if ($op === 'dropColumn') {
                    if (!isset($cols[$a])) {
                        throw new \RuntimeException("dropColumn(): column {$t}.{$a} does not exist");
                    }
                    unset($cols[$a]);
                    foreach ($constraints as $i => $con) {
                        if ($mentions($con, $a)) {
                            if (preg_match('/^(CONSTRAINT\s+\S+\s+)?PRIMARY\b/i', $con)) {
                                throw new \RuntimeException("dropColumn(): {$t}.{$a} is part of the primary key");
                            }
                            unset($constraints[$i]);
                        }
                    }
                    foreach ($indexes as $i => $ix) {
                        if ($mentions((string)$ix['sql'], $a)) {
                            unset($indexes[$i]);
                        }
                    }
                } elseif ($op === 'dropForeign') {
                    $found = false;
                    foreach ($constraints as $i => $con) {
                        if (preg_match('/FOREIGN\s+KEY\s*\(([^)]*)\)/i', $con, $m)) {
                            $fcols = array_map(fn ($x) => trim($x, " \"`[]"), explode(',', $m[1]));
                            if ($bp->indexName('foreign', $fcols) === $a || preg_match('/^CONSTRAINT\s+["`]?' . preg_quote($a, '/') . '["`]?\s/i', $con)) {
                                unset($constraints[$i]);
                                $found = true;
                            }
                        }
                    }
                    foreach ($cols as $name => $def) {
                        if ($bp->indexName('foreign', [$name]) === $a && preg_match('/\sREFERENCES\s/i', $def)) {
                            $cols[$name] = (string)preg_replace('/\s+REFERENCES\s.*$/is', '', $def);
                            $found = true;
                        }
                    }
                    if (!$found) {
                        throw new \RuntimeException("dropForeign(): no foreign key $a on $t");
                    }
                }
            }
            foreach ($bp->allForeigns() as $f) {
                if (!$bp->adds($f->columns[0])) {
                    $constraints[] = 'FOREIGN KEY (' . implode(', ', array_map($q, $f->columns)) . ') ' . $bp->referencesSql('sqlite', $f);
                }
            }
            foreach ($bp->allIndexes() as [$type, $columns]) {
                if ($type === 'primary') {
                    $constraints[] = 'PRIMARY KEY (' . implode(', ', array_map($q, $columns)) . ')';
                }
            }
            // 3. copy: new table, rows, drop the old one, rename, indexes, AUTOINCREMENT counter
            $tmp = 'phpn_rebuild_' . $t;
            $seq = null;
            try {
                $st = $db->pdo->prepare('SELECT seq FROM sqlite_sequence WHERE name = ?');
                $st->execute([$t]);
                $seq = $st->fetchColumn();
            } catch (\PDOException $e) {
                // no AUTOINCREMENT table in the database
            }
            $names = implode(', ', array_map($q, array_keys($cols)));
            $db->exec('CREATE TABLE ' . $q($tmp) . ' (' . implode(', ', array_merge(array_values($cols), $constraints)) . ')');
            $db->exec('INSERT INTO ' . $q($tmp) . " ($names) SELECT $names FROM " . $q($t));
            $db->exec('DROP TABLE ' . $q($t));
            $db->exec('ALTER TABLE ' . $q($tmp) . ' RENAME TO ' . $q($t));
            foreach ($indexes as $ix) {
                $db->exec((string)$ix['sql']);
            }
            if ($seq !== false && $seq !== null) {
                $db->run('UPDATE sqlite_sequence SET seq = MAX(seq, ?) WHERE name = ?', [(int)$seq, $t]);
            }
            // 4. new indexes
            foreach ($bp->toSql('sqlite', true) as $sql) {
                $db->exec($sql);
            }
            if ($toggled) {
                $bad = $db->pdo->query('PRAGMA foreign_key_check')->fetchAll(\PDO::FETCH_ASSOC);
                if ($bad) {
                    throw new \RuntimeException("SQLite: after rebuilding $t, rows of {$bad[0]['table']} reference missing rows of {$bad[0]['parent']}");
                }
            }
            if ($own) {
                Db::commit($db);
            }
        } catch (\Throwable $e) {
            if ($own) {
                Db::rollBack($db);
            }
            throw $e;
        } finally {
            if ($toggled) {
                $db->exec('PRAGMA foreign_keys = ON');
            }
        }
    }
}

/** the columns, indexes and foreign keys of one Schema::create() / Schema::table() call */
final class Blueprint
{
    /** @var list<ColumnDefinition> */
    public array $columns = [];
    /** @var list<array{0: string, 1: list<string>, 2: string}> indexes: [unique|index|primary, columns, name] */
    public array $indexes = [];
    /** @var list<ForeignKeyDefinition> */
    public array $foreigns = [];
    /** @var list<array{0: string, 1: string, 2: string}> changes of an existing table: [dropColumn|renameColumn|dropIndex|dropForeign, a, b] */
    public array $changes = [];

    public function __construct(public string $table, public bool $creating = false)
    {
    }

    private function add(string $type, string $name, array $params = []): ColumnDefinition
    {
        $c = new ColumnDefinition($type, $name, $params);
        $this->columns[] = $c;
        return $c;
    }

    // ---- columns ----

    /** auto-increment primary key "id" (BIGINT in PostgreSQL / MySQL) */
    public function id(string $column = 'id'): ColumnDefinition
    {
        return $this->add('bigIncrements', $column);
    }

    public function bigIncrements(string $column): ColumnDefinition
    {
        return $this->add('bigIncrements', $column);
    }

    public function increments(string $column): ColumnDefinition
    {
        return $this->add('increments', $column);
    }

    public function string(string $column, int $length = 255): ColumnDefinition
    {
        return $this->add('string', $column, ['length' => $length]);
    }

    public function char(string $column, int $length = 255): ColumnDefinition
    {
        return $this->add('char', $column, ['length' => $length]);
    }

    public function text(string $column): ColumnDefinition
    {
        return $this->add('text', $column);
    }

    public function mediumText(string $column): ColumnDefinition
    {
        return $this->add('mediumText', $column);
    }

    public function longText(string $column): ColumnDefinition
    {
        return $this->add('longText', $column);
    }

    public function integer(string $column): ColumnDefinition
    {
        return $this->add('integer', $column);
    }

    public function bigInteger(string $column): ColumnDefinition
    {
        return $this->add('bigInteger', $column);
    }

    public function smallInteger(string $column): ColumnDefinition
    {
        return $this->add('smallInteger', $column);
    }

    public function tinyInteger(string $column): ColumnDefinition
    {
        return $this->add('tinyInteger', $column);
    }

    public function unsignedInteger(string $column): ColumnDefinition
    {
        return $this->add('integer', $column)->unsigned();
    }

    public function unsignedBigInteger(string $column): ColumnDefinition
    {
        return $this->add('bigInteger', $column)->unsigned();
    }

    public function float(string $column): ColumnDefinition
    {
        return $this->add('float', $column);
    }

    public function double(string $column): ColumnDefinition
    {
        return $this->add('double', $column);
    }

    /** read back as float */
    public function decimal(string $column, int $total = 8, int $places = 2): ColumnDefinition
    {
        return $this->add('decimal', $column, ['total' => $total, 'places' => $places]);
    }

    public function boolean(string $column): ColumnDefinition
    {
        return $this->add('boolean', $column);
    }

    /** 'YYYY-MM-DD' text */
    public function date(string $column): ColumnDefinition
    {
        return $this->add('date', $column);
    }

    /** 'HH:MM:SS' text */
    public function time(string $column): ColumnDefinition
    {
        return $this->add('time', $column);
    }

    /** unix seconds (int), like timestamp() */
    public function dateTime(string $column): ColumnDefinition
    {
        return $this->add('timestamp', $column);
    }

    /** unix seconds (int); ->useCurrent() — defaults to the insert time */
    public function timestamp(string $column): ColumnDefinition
    {
        return $this->add('timestamp', $column);
    }

    /** arrays stored as JSON (decoded on read) */
    public function json(string $column): ColumnDefinition
    {
        return $this->add('json', $column);
    }

    public function uuid(string $column = 'uuid'): ColumnDefinition
    {
        return $this->add('uuid', $column);
    }

    /** text limited to $allowed (CHECK constraint; ENUM in MySQL) */
    public function enum(string $column, array $allowed): ColumnDefinition
    {
        return $this->add('enum', $column, ['allowed' => $allowed]);
    }

    /** key column of another table (BIGINT UNSIGNED in MySQL); ->constrained() adds the foreign key */
    public function foreignId(string $column): ColumnDefinition
    {
        return $this->add('bigInteger', $column)->unsigned();
    }

    /** foreignId() named after a model: foreignIdFor(User::class) -> user_id */
    public function foreignIdFor(string $model, string $column = ''): ColumnDefinition
    {
        return $this->foreignId($column !== '' ? $column : $model::foreignKey());
    }

    /** nullable created_at / updated_at (unix seconds), filled by Phpn\Model */
    public function timestamps(): void
    {
        $this->timestamp('created_at')->nullable();
        $this->timestamp('updated_at')->nullable();
    }

    public function nullableTimestamps(): void
    {
        $this->timestamps();
    }

    /** polymorphic relation columns: morphs('commentable') -> commentable_type, commentable_id and an index on both */
    public function morphs(string $name, string $indexName = ''): void
    {
        $this->string("{$name}_type");
        $this->unsignedBigInteger("{$name}_id");
        $this->index(["{$name}_type", "{$name}_id"], $indexName);
    }

    /** morphs() with nullable columns (an optional owner) */
    public function nullableMorphs(string $name, string $indexName = ''): void
    {
        $this->string("{$name}_type")->nullable();
        $this->unsignedBigInteger("{$name}_id")->nullable();
        $this->index(["{$name}_type", "{$name}_id"], $indexName);
    }

    /** removes the morphs() columns and their index */
    public function dropMorphs(string $name, string $indexName = ''): void
    {
        $this->dropIndex($indexName !== '' ? $indexName : ["{$name}_type", "{$name}_id"]);
        $this->dropColumn("{$name}_type", "{$name}_id");
    }

    /** nullable deleted_at (unix seconds) for models with SOFT_DELETES */
    public function softDeletes(string $column = 'deleted_at'): ColumnDefinition
    {
        return $this->timestamp($column)->nullable();
    }

    // ---- indexes and foreign keys ----

    /** composite primary key (e.g. a pivot table): $t->primary(['post_id', 'tag_id']) */
    public function primary(string|array $columns, string $name = ''): void
    {
        $this->indexes[] = ['primary', (array)$columns, $name];
    }

    public function unique(string|array $columns, string $name = ''): void
    {
        $this->indexes[] = ['unique', (array)$columns, $name];
    }

    public function index(string|array $columns, string $name = ''): void
    {
        $this->indexes[] = ['index', (array)$columns, $name];
    }

    /** $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete() */
    public function foreign(string|array $columns, string $name = ''): ForeignKeyDefinition
    {
        $f = new ForeignKeyDefinition((array)$columns, $name);
        $this->foreigns[] = $f;
        return $f;
    }

    // ---- changes of an existing table (Schema::table) ----

    public function dropColumn(string|array ...$columns): void
    {
        foreach ($columns as $c) {
            foreach ((array)$c as $name) {
                $this->changes[] = ['dropColumn', $name, ''];
            }
        }
    }

    public function dropTimestamps(): void
    {
        $this->dropColumn('created_at', 'updated_at');
    }

    public function dropSoftDeletes(string $column = 'deleted_at'): void
    {
        $this->dropColumn($column);
    }

    public function renameColumn(string $from, string $to): void
    {
        $this->changes[] = ['renameColumn', $from, $to];
    }

    /** by name, or by columns (the default name: posts_user_id_created_at_index) */
    public function dropIndex(string|array $index): void
    {
        $this->changes[] = ['dropIndex', is_array($index) ? $this->indexName('index', $index) : $index, ''];
    }

    public function dropUnique(string|array $index): void
    {
        $this->changes[] = ['dropIndex', is_array($index) ? $this->indexName('unique', $index) : $index, ''];
    }

    /** PostgreSQL / MySQL only (SQLite cannot change the foreign keys of a table) */
    public function dropForeign(string|array $index): void
    {
        $this->changes[] = ['dropForeign', is_array($index) ? $this->indexName('foreign', $index) : $index, ''];
    }

    // ---- SQL ----

    /** default index name, as Laravel makes it: posts_user_id_created_at_index */
    public function indexName(string $type, array $columns): string
    {
        return strtolower(str_replace(['-', '.'], '_', $this->table . '_' . implode('_', $columns) . '_' . $type));
    }

    /** quoted identifier: "name" (`name` in MySQL) */
    public static function wrap(string $driver, string $name): string
    {
        return $driver === 'mysql' ? '`' . str_replace('`', '``', $name) . '`' : '"' . str_replace('"', '""', $name) . '"';
    }

    private function cols(string $driver, array $columns): string
    {
        return implode(', ', array_map(fn ($c) => self::wrap($driver, (string)$c), $columns));
    }

    /** Schema::table() on SQLite: changes ALTER TABLE cannot make (the table is rebuilt) */
    public function needsRebuild(Db $db): bool
    {
        foreach ($this->columns as $c) {
            if ($c->change) {
                return true;
            }
        }
        foreach ($this->allForeigns() as $f) {
            if (count($f->columns) !== 1 || !$this->adds($f->columns[0])) {
                return true;
            }
        }
        foreach ($this->allIndexes() as [$type]) {
            if ($type === 'primary') {
                return true;
            }
        }
        $drop = [];
        foreach ($this->changes as [$op, $a]) {
            if ($op === 'dropForeign') {
                return true;
            }
            if ($op === 'dropColumn') {
                $drop[strtolower($a)] = true;
            }
        }
        if (!$drop) {
            return false;
        }
        // SQLite's DROP COLUMN fails for a column that is indexed, part of a key or of a foreign key
        $t = self::wrap('sqlite', $this->table);
        $dropped = [];
        foreach ($this->changes as [$op, $a]) {
            if ($op === 'dropIndex') {
                $dropped[$a] = true;
            }
        }
        foreach ($db->pdo->query("PRAGMA index_list($t)")->fetchAll(\PDO::FETCH_ASSOC) as $ix) {
            if (isset($dropped[$ix['name']])) {
                continue;
            }
            foreach ($db->pdo->query('PRAGMA index_info(' . self::wrap('sqlite', (string)$ix['name']) . ')')->fetchAll(\PDO::FETCH_ASSOC) as $ic) {
                if (isset($drop[strtolower((string)$ic['name'])])) {
                    return true;
                }
            }
        }
        foreach ($db->pdo->query("PRAGMA foreign_key_list($t)")->fetchAll(\PDO::FETCH_ASSOC) as $fk) {
            if (isset($drop[strtolower((string)$fk['from'])])) {
                return true;
            }
        }
        foreach ($db->pdo->query("PRAGMA table_info($t)")->fetchAll(\PDO::FETCH_ASSOC) as $c) {
            if ((int)$c['pk'] > 0 && isset($drop[strtolower((string)$c['name'])])) {
                return true;
            }
        }
        return false;
    }

    /** the parts of a CREATE TABLE body: column definitions and table constraints (split at top-level commas) */
    public static function splitDefinitions(string $body): array
    {
        $parts = [];
        $cur = '';
        $depth = 0;
        $quote = '';
        $n = strlen($body);
        for ($i = 0; $i < $n; $i++) {
            $ch = $body[$i];
            if ($quote !== '') {
                $cur .= $ch;
                if ($ch === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($ch === '"' || $ch === "'" || $ch === '`' || $ch === '[') {
                $quote = $ch === '[' ? ']' : $ch;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
            } elseif ($ch === ',' && $depth === 0) {
                $parts[] = trim($cur);
                $cur = '';
                continue;
            }
            $cur .= $ch;
        }
        if (trim($cur) !== '') {
            $parts[] = trim($cur);
        }
        return $parts;
    }

    /** the definition of one column ("name" TYPE NULL DEFAULT ...) */
    public function columnDefinition(string $driver, ColumnDefinition $c): string
    {
        return $this->columnSql($driver, $c);
    }

    /** REFERENCES "table" ("id") ON DELETE ... of a foreign key */
    public function referencesSql(string $driver, ForeignKeyDefinition $f): string
    {
        return $this->references($driver, $f);
    }

    /** foreign keys of foreign() and of ->constrained() columns */
    public function allForeigns(): array
    {
        $out = $this->foreigns;
        foreach ($this->columns as $c) {
            if ($c->foreign !== null) {
                $out[] = $c->foreign;
            }
        }
        return $out;
    }

    /** indexes of index() / unique() / primary() and of the column modifiers: [type, columns, name] */
    public function allIndexes(): array
    {
        $out = [];
        foreach ($this->columns as $c) {
            if ($c->primary) {
                $out[] = ['primary', [$c->name], ''];
            }
            if ($c->unique) {
                $out[] = ['unique', [$c->name], ''];
            }
            if ($c->index) {
                $out[] = ['index', [$c->name], ''];
            }
        }
        return array_merge($out, $this->indexes);
    }

    /**
     * @return list<string> the statements for $driver (sqlite | pgsql | mysql)
     * ($indexesOnly: just the CREATE INDEX statements — the SQLite rebuild does the rest)
     */
    public function toSql(string $driver, bool $indexesOnly = false): array
    {
        if (!in_array($driver, ['sqlite', 'pgsql', 'mysql'], true)) {
            throw new \RuntimeException("Schema: unsupported database driver '$driver' (sqlite, pgsql, mysql)");
        }
        $t = self::wrap($driver, $this->table);
        $indexes = [];
        $foreigns = $this->foreigns;
        foreach ($this->columns as $c) {
            if ($c->primary) {
                $indexes[] = ['primary', [$c->name], ''];
            }
            if ($c->unique) {
                $indexes[] = ['unique', [$c->name], ''];
            }
            if ($c->index) {
                $indexes[] = ['index', [$c->name], ''];
            }
            if ($c->foreign !== null) {
                $foreigns[] = $c->foreign;
            }
        }
        foreach ($this->indexes as $ix) {
            $indexes[] = $ix;
        }
        $out = [];
        if ($indexesOnly) {
            foreach ($indexes as [$type, $columns, $name]) {
                if ($type !== 'primary') {
                    $name = $name !== '' ? $name : $this->indexName($type, $columns);
                    $out[] = 'CREATE ' . ($type === 'unique' ? 'UNIQUE ' : '') . 'INDEX ' . self::wrap($driver, $name) . " ON $t (" . $this->cols($driver, $columns) . ')';
                }
            }
            return $out;
        }
        $inline = []; // SQLite, existing table: column -> REFERENCES clause of a new column
        if ($driver === 'sqlite' && !$this->creating) {
            foreach ($this->columns as $c) {
                if ($c->change) {
                    throw new \RuntimeException("SQLite: change() of {$this->table}.{$c->name} rebuilds the table — Schema::table() does it, toSql() cannot show it");
                }
            }
            foreach ($foreigns as $f) {
                if (count($f->columns) !== 1 || !$this->adds($f->columns[0])) {
                    throw new \RuntimeException("SQLite cannot add a foreign key to the existing table {$this->table}: add it with the new column (foreignId()->constrained())");
                }
                $inline[$f->columns[0]] = ' ' . $this->references($driver, $f);
            }
            $foreigns = [];
        }
        if ($this->creating) {
            $defs = [];
            foreach ($this->columns as $c) {
                $defs[] = $this->columnSql($driver, $c);
            }
            foreach ($indexes as $ix) {
                if ($ix[0] === 'primary') {
                    $defs[] = 'PRIMARY KEY (' . $this->cols($driver, $ix[1]) . ')';
                }
            }
            foreach ($foreigns as $f) {
                $defs[] = ($driver === 'sqlite' ? '' : 'CONSTRAINT ' . self::wrap($driver, $this->foreignName($f)) . ' ')
                    . 'FOREIGN KEY (' . $this->cols($driver, $f->columns) . ') ' . $this->references($driver, $f);
            }
            $out[] = "CREATE TABLE $t (" . implode(', ', $defs) . ')';
            $foreigns = [];
        } else {
            // order: drop foreign keys / indexes, renames, change(), drop columns, add columns, then new indexes / foreign keys
            $renamedFrom = [];
            foreach ($this->changes as [$op, $a, $b]) {
                if ($op === 'renameColumn') {
                    $renamedFrom[$a] = $b;
                }
            }
            $early = []; // change() of a column by its old name (changed, then renamed)
            foreach ($this->columns as $c) {
                if ($c->change && isset($renamedFrom[$c->name]) && !in_array($c->name, $renamedFrom, true)) {
                    $early[$c->name] = true;
                }
            }
            foreach ($this->changes as [$op, $a, $b]) {
                if ($op !== 'dropColumn' && $op !== 'renameColumn') {
                    $out[] = $this->changeStatement($driver, $op, $a, $b);
                }
            }
            foreach ($this->columns as $c) {
                if ($c->change && isset($early[$c->name])) {
                    array_push($out, ...$this->changeSql($driver, $c));
                }
            }
            foreach ($this->changes as [$op, $a, $b]) {
                if ($op === 'renameColumn') {
                    $out[] = $this->changeStatement($driver, $op, $a, $b);
                }
            }
            foreach ($this->columns as $c) {
                if ($c->change && !isset($early[$c->name])) {
                    array_push($out, ...$this->changeSql($driver, $c));
                }
            }
            foreach ($this->changes as [$op, $a, $b]) {
                if ($op === 'dropColumn') {
                    $out[] = $this->changeStatement($driver, $op, $a, $b);
                }
            }
            foreach ($this->columns as $c) {
                if (!$c->change) {
                    $out[] = "ALTER TABLE $t ADD COLUMN " . $this->columnSql($driver, $c) . ($inline[$c->name] ?? '');
                }
            }
        }
        foreach ($indexes as $ix) {
            [$type, $columns, $name] = $ix;
            if ($type === 'primary') {
                if (!$this->creating) {
                    $out[] = "ALTER TABLE $t ADD PRIMARY KEY (" . $this->cols($driver, $columns) . ')';
                }
                continue;
            }
            $name = $name !== '' ? $name : $this->indexName($type, $columns);
            $out[] = 'CREATE ' . ($type === 'unique' ? 'UNIQUE ' : '') . 'INDEX ' . self::wrap($driver, $name) . " ON $t (" . $this->cols($driver, $columns) . ')';
        }
        foreach ($foreigns as $f) {
            $out[] = "ALTER TABLE $t ADD CONSTRAINT " . self::wrap($driver, $this->foreignName($f)) . ' FOREIGN KEY (' . $this->cols($driver, $f->columns) . ') ' . $this->references($driver, $f);
        }
        return $out;
    }

    /** one Schema::table() change: dropColumn, renameColumn, dropIndex, dropForeign */
    private function changeStatement(string $driver, string $op, string $a, ?string $b): string
    {
        $t = self::wrap($driver, $this->table);
        return match ($op) {
            'dropColumn' => "ALTER TABLE $t DROP COLUMN " . self::wrap($driver, $a),
            'renameColumn' => "ALTER TABLE $t RENAME COLUMN " . self::wrap($driver, $a) . ' TO ' . self::wrap($driver, (string)$b),
            'dropIndex' => $driver === 'mysql' ? "ALTER TABLE $t DROP INDEX " . self::wrap($driver, $a) : 'DROP INDEX ' . self::wrap($driver, $a),
            default => match ($driver) {
                'mysql' => "ALTER TABLE $t DROP FOREIGN KEY " . self::wrap($driver, $a),
                'pgsql' => "ALTER TABLE $t DROP CONSTRAINT " . self::wrap($driver, $a),
                default => throw new \RuntimeException("SQLite cannot drop the foreign key $a of {$this->table}"),
            },
        };
    }

    /** ALTER statements of a ->change()d column (PostgreSQL: type, NULL, default; MySQL: MODIFY) */
    private function changeSql(string $driver, ColumnDefinition $c): array
    {
        $t = self::wrap($driver, $this->table);
        $n = self::wrap($driver, $c->name);
        if ($driver === 'mysql') {
            return ["ALTER TABLE $t MODIFY " . $this->columnSql($driver, $c)];
        }
        if ($c->type === 'increments' || $c->type === 'bigIncrements') {
            throw new \RuntimeException("change(): {$this->table}.{$c->name} cannot become an auto-increment key");
        }
        $type = $this->typeSql($driver, $c);
        $out = ["ALTER TABLE $t ALTER COLUMN $n TYPE $type USING $n::$type"];
        $out[] = "ALTER TABLE $t ALTER COLUMN $n " . ($c->nullable ? 'DROP NOT NULL' : 'SET NOT NULL');
        if ($c->useCurrent) {
            $out[] = "ALTER TABLE $t ALTER COLUMN $n SET DEFAULT " . Db::nowSql($driver);
        } elseif ($c->hasDefault) {
            $out[] = "ALTER TABLE $t ALTER COLUMN $n SET DEFAULT " . self::literal($driver, $c->default);
        } else {
            $out[] = "ALTER TABLE $t ALTER COLUMN $n DROP DEFAULT";
        }
        return $out;
    }

    public function adds(string $column): bool
    {
        foreach ($this->columns as $c) {
            if ($c->name === $column && !$c->change) {
                return true;
            }
        }
        return false;
    }

    private function foreignName(ForeignKeyDefinition $f): string
    {
        return $f->name !== '' ? $f->name : $this->indexName('foreign', $f->columns);
    }

    private function references(string $driver, ForeignKeyDefinition $f): string
    {
        if ($f->on === '') {
            throw new \RuntimeException("foreign key {$this->table}(" . implode(', ', $f->columns) . '): the referenced table is missing (->on(\'users\') or ->constrained())');
        }
        $sql = 'REFERENCES ' . self::wrap($driver, $f->on) . ' (' . $this->cols($driver, $f->references) . ')';
        if ($f->onDelete !== '') {
            $sql .= ' ON DELETE ' . strtoupper($f->onDelete);
        }
        if ($f->onUpdate !== '') {
            $sql .= ' ON UPDATE ' . strtoupper($f->onUpdate);
        }
        return $sql;
    }

    private function columnSql(string $driver, ColumnDefinition $c): string
    {
        $name = self::wrap($driver, $c->name);
        if ($c->type === 'increments' || $c->type === 'bigIncrements') {
            return $name . ' ' . match ($driver) {
                'pgsql' => $c->type === 'increments' ? 'SERIAL PRIMARY KEY' : 'BIGSERIAL PRIMARY KEY',
                'mysql' => ($c->type === 'increments' ? 'INT' : 'BIGINT') . ' UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY',
                default => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            };
        }
        $sql = $name . ' ' . $this->typeSql($driver, $c);
        if ($c->unsigned && $driver === 'mysql') {
            $sql .= ' UNSIGNED';
        }
        $sql .= $c->nullable ? ' NULL' : ' NOT NULL';
        if ($c->useCurrent) {
            $sql .= ' DEFAULT ' . Db::nowSql($driver);
        } elseif ($c->hasDefault) {
            $sql .= ' DEFAULT ' . self::literal($driver, $c->default);
        }
        if ($c->type === 'enum' && $driver !== 'mysql') {
            $sql .= " CHECK ($name IN (" . implode(', ', array_map(fn ($v) => self::literal($driver, (string)$v), $c->params['allowed'])) . '))';
        }
        return $sql;
    }

    private function typeSql(string $driver, ColumnDefinition $c): string
    {
        $p = $c->params;
        $pg = $driver === 'pgsql';
        $my = $driver === 'mysql';
        return match ($c->type) {
            'string' => 'VARCHAR(' . $p['length'] . ')',
            'char' => 'CHAR(' . $p['length'] . ')',
            'mediumText' => $my ? 'MEDIUMTEXT' : 'TEXT',
            'longText' => $my ? 'LONGTEXT' : 'TEXT',
            'integer' => $my ? 'INT' : 'INTEGER',
            'bigInteger' => $driver === 'sqlite' ? 'INTEGER' : 'BIGINT',
            'smallInteger' => $driver === 'sqlite' ? 'INTEGER' : 'SMALLINT',
            'tinyInteger' => $my ? 'TINYINT' : ($pg ? 'SMALLINT' : 'INTEGER'),
            'float' => $driver === 'sqlite' ? 'REAL' : ($pg ? 'REAL' : 'FLOAT'),
            'double' => $driver === 'sqlite' ? 'REAL' : ($pg ? 'DOUBLE PRECISION' : 'DOUBLE'),
            'decimal' => 'DECIMAL(' . $p['total'] . ', ' . $p['places'] . ')',
            'boolean' => $my ? 'TINYINT(1)' : 'BOOLEAN',
            'date' => 'DATE',
            'time' => 'TIME',
            'timestamp' => $driver === 'sqlite' ? 'TIMESTAMP' : 'BIGINT',
            'json' => $driver === 'sqlite' ? 'JSON TEXT' : ($pg ? 'JSONB' : 'JSON'),
            'uuid' => $pg ? 'UUID' : 'CHAR(36)',
            'enum' => $my ? 'ENUM(' . implode(', ', array_map(fn ($v) => self::literal($driver, (string)$v), $p['allowed'])) . ')' : 'VARCHAR(255)',
            default => 'TEXT',
        };
    }

    private static function literal(string $driver, mixed $v): string
    {
        return match (true) {
            $v === null => 'NULL',
            is_bool($v) => $driver === 'pgsql' ? ($v ? 'TRUE' : 'FALSE') : ($v ? '1' : '0'),
            is_int($v) || is_float($v) => (string)$v,
            is_array($v) => "'" . str_replace("'", "''", (string)json_encode($v)) . "'",
            default => "'" . str_replace("'", "''", (string)$v) . "'",
        };
    }
}

/** one column of a Blueprint; the modifiers return the column: $t->string('title')->nullable()->default('') */
final class ColumnDefinition
{
    public bool $nullable = false;
    public bool $hasDefault = false;
    public mixed $default = null;
    public bool $unsigned = false;
    public bool $useCurrent = false;
    public bool $primary = false;
    public bool $unique = false;
    public bool $index = false;
    public ?ForeignKeyDefinition $foreign = null;
    /** ->change(): alters the existing column instead of adding it */
    public bool $change = false;

    public function __construct(public string $type, public string $name, public array $params = [])
    {
    }

    /**
     * Schema::table(): changes the existing column to this definition (type, NULL, default):
     *   $t->string('title', 500)->nullable()->change();   // PostgreSQL ALTER COLUMN, MySQL MODIFY, SQLite: the table is rebuilt
     */
    public function change(): ColumnDefinition
    {
        $this->change = true;
        return $this;
    }

    public function nullable(bool $value = true): ColumnDefinition
    {
        $this->nullable = $value;
        return $this;
    }

    public function default(mixed $value): ColumnDefinition
    {
        $this->hasDefault = true;
        $this->default = $value;
        return $this;
    }

    public function unsigned(): ColumnDefinition
    {
        $this->unsigned = true;
        return $this;
    }

    /** timestamp(): defaults to the insert time (unix seconds) */
    public function useCurrent(): ColumnDefinition
    {
        $this->useCurrent = true;
        return $this;
    }

    public function primary(): ColumnDefinition
    {
        $this->primary = true;
        return $this;
    }

    public function unique(): ColumnDefinition
    {
        $this->unique = true;
        return $this;
    }

    public function index(): ColumnDefinition
    {
        $this->index = true;
        return $this;
    }

    /** foreign key to $table (default: from the column name, user_id -> users) */
    public function constrained(string $table = '', string $column = 'id'): ForeignKeyDefinition
    {
        if ($table === '') {
            $table = Model::plural((string)preg_replace('/_' . preg_quote($column, '/') . '$/', '', $this->name));
        }
        return $this->references($column)->on($table);
    }

    /** $t->foreignId('author_id')->references('id')->on('users') */
    public function references(string $column): ForeignKeyDefinition
    {
        $this->foreign = new ForeignKeyDefinition([$this->name]);
        return $this->foreign->references($column);
    }
}

/** a foreign key: ->references('id')->on('users')->cascadeOnDelete() */
final class ForeignKeyDefinition
{
    public string $on = '';
    /** @var list<string> */
    public array $references = ['id'];
    public string $onDelete = '';
    public string $onUpdate = '';

    public function __construct(public array $columns, public string $name = '')
    {
    }

    public function references(string|array $columns): ForeignKeyDefinition
    {
        $this->references = (array)$columns;
        return $this;
    }

    public function on(string $table): ForeignKeyDefinition
    {
        $this->on = $table;
        return $this;
    }

    /** 'cascade', 'restrict', 'set null', 'no action' */
    public function onDelete(string $action): ForeignKeyDefinition
    {
        $this->onDelete = $action;
        return $this;
    }

    public function onUpdate(string $action): ForeignKeyDefinition
    {
        $this->onUpdate = $action;
        return $this;
    }

    public function cascadeOnDelete(): ForeignKeyDefinition
    {
        return $this->onDelete('cascade');
    }

    public function restrictOnDelete(): ForeignKeyDefinition
    {
        return $this->onDelete('restrict');
    }

    public function nullOnDelete(): ForeignKeyDefinition
    {
        return $this->onDelete('set null');
    }

    public function noActionOnDelete(): ForeignKeyDefinition
    {
        return $this->onDelete('no action');
    }

    public function cascadeOnUpdate(): ForeignKeyDefinition
    {
        return $this->onUpdate('cascade');
    }

    public function restrictOnUpdate(): ForeignKeyDefinition
    {
        return $this->onUpdate('restrict');
    }
}
