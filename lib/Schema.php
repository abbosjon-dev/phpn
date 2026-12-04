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
        $db->pdo->exec('DROP TABLE ' . Blueprint::wrap($db->driver, $table));
        unset($db->types[$table]);
    }

    public static function dropIfExists(string $table): void
    {
        $db = self::connection();
        $db->pdo->exec('DROP TABLE IF EXISTS ' . Blueprint::wrap($db->driver, $table));
        unset($db->types[$table]);
    }

    public static function rename(string $from, string $to): void
    {
        $db = self::connection();
        $db->pdo->exec('ALTER TABLE ' . Blueprint::wrap($db->driver, $from) . ' RENAME TO ' . Blueprint::wrap($db->driver, $to));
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
            $db->pdo->exec('PRAGMA foreign_keys = OFF');
        } elseif ($db->driver === 'mysql') {
            $db->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        }
        try {
            foreach ($tables as $t) {
                $db->pdo->exec('DROP TABLE IF EXISTS ' . Blueprint::wrap($db->driver, $t) . ($db->driver === 'pgsql' ? ' CASCADE' : ''));
                unset($db->types[$t]);
            }
        } finally {
            if ($db->driver === 'sqlite') {
                $db->pdo->exec('PRAGMA foreign_keys = ON');
            } elseif ($db->driver === 'mysql') {
                $db->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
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
        foreach ($bp->toSql($db->driver) as $sql) {
            $db->pdo->exec($sql);
        }
        unset($db->types[$bp->table]); // column types (used to cast values) are read again from the table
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

    /** @return list<string> the statements for $driver (sqlite | pgsql | mysql) */
    public function toSql(string $driver): array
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
        $inline = []; // SQLite, existing table: column -> REFERENCES clause of a new column
        if ($driver === 'sqlite' && !$this->creating) {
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
            foreach ($this->columns as $c) {
                $out[] = "ALTER TABLE $t ADD COLUMN " . $this->columnSql($driver, $c) . ($inline[$c->name] ?? '');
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
        foreach ($this->changes as $ch) {
            [$op, $a, $b] = $ch;
            $out[] = match ($op) {
                'dropColumn' => "ALTER TABLE $t DROP COLUMN " . self::wrap($driver, $a),
                'renameColumn' => "ALTER TABLE $t RENAME COLUMN " . self::wrap($driver, $a) . ' TO ' . self::wrap($driver, $b),
                'dropIndex' => $driver === 'mysql' ? "ALTER TABLE $t DROP INDEX " . self::wrap($driver, $a) : 'DROP INDEX ' . self::wrap($driver, $a),
                default => match ($driver) {
                    'mysql' => "ALTER TABLE $t DROP FOREIGN KEY " . self::wrap($driver, $a),
                    'pgsql' => "ALTER TABLE $t DROP CONSTRAINT " . self::wrap($driver, $a),
                    default => throw new \RuntimeException("SQLite cannot drop the foreign key $a of {$this->table}"),
                },
            };
        }
        return $out;
    }

    private function adds(string $column): bool
    {
        foreach ($this->columns as $c) {
            if ($c->name === $column) {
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
            $sql .= ' DEFAULT ' . match ($driver) {
                'pgsql' => '(EXTRACT(EPOCH FROM CURRENT_TIMESTAMP)::BIGINT)',
                'mysql' => '(UNIX_TIMESTAMP())',
                default => "(strftime('%s','now'))",
            };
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

    public function __construct(public string $type, public string $name, public array $params = [])
    {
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
