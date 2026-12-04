<?php
// phpn models (Active Record on top of db()) and migrations.
//
//   class Task extends Model                  // table: tasks (or const TABLE = '...')
//   {
//       public int $id = 0;
//       public string $title = '';
//       public bool $done = false;
//   }
//
//   Task::all();  Task::find(3);  Task::where('done', false)->latest()->get();
//   $t = Task::create(title: 'Buy milk');  $t->done = true;  $t->save();  $t->delete();
//
// Relations (methods of the model):
//   public function tasks(): ModelQuery { return $this->hasMany(Task::class); }        // tasks.project_id
//   public function project(): ?Project { return $this->belongsTo(Project::class); }   // $this->project_id
//   public function profile(): ?Profile { return $this->hasOne(Profile::class); }      // profiles.user_id
//   public function tags(): ModelQuery { return $this->belongsToMany(Tag::class); }    // pivot post_tag
//   $post->tags()->attach([1, 2]);  ->detach(3);  ->sync([1, 3]);  ->toggle([2]);  $post->tags[0]->pivot->post_id
//
// Eager loading (one query per relation instead of one per row) and pagination:
//   Project::with('tasks')->get();   $project->tasks;   $project->load('tasks');   Task::with('project.brief')->get();
//   Task::latest()->paginate(page: 2, perPage: 20);   // Paginator: {data, page, perPage, total, lastPage}
//
// Validation and mass assignment (rules: the same syntax as $r->validate() / form()):
//   const RULES = ['title' => 'required|string|max:200', 'priority' => 'in:low,normal,high', 'due' => 'nullable|date'];
//   const FILLABLE = ['title', 'priority', 'due'];     // or const GUARDED = ['id', 'owner_id']
//   Task::create($r->all());   // unknown / guarded keys are dropped; invalid -> HttpError 422 {"errors": {...}}
//   $task->validate();  $task->errors();               // check without throwing
//
// Timestamps, soft deletes, transactions:
//   public ?int $created_at = null;  public ?int $updated_at = null;     // filled by save() / create() (const TIMESTAMPS = false: off)
//   const SOFT_DELETES = true;  public ?int $deleted_at = null;          // delete() sets deleted_at; queries skip trashed rows
//   Task::withTrashed()->get();  Task::onlyTrashed()->get();  $task->restore();  $task->forceDelete();
//   Db::transaction(fn () => ...);   // commit / rollback + rethrow; nested calls use SAVEPOINTs
//
// Migrations: database/migrations/2026_12_04_000001_create_tasks_table.php (phpn make:migration create_tasks_table)
//   class CreateTasksTable extends Migration
//   {
//       public function up(Db $db): void
//       {
//           Schema::create('tasks', function (Blueprint $t) { $t->id(); $t->string('title'); $t->timestamps(); });
//       }
//       public function down(Db $db): void { Schema::dropIfExists('tasks'); }   // (lib/Schema.php; $db->table(...) works too)
//   }
// Pending migrations run automatically when the database is opened (db(), new Server(db: ...)).

namespace Phpn;

use Phpn\Http\HttpError;
use Phpn\Web\Db;
use Phpn\Web\Query;

abstract class Model implements \JsonSerializable
{
    /** table name; '' — the class name in snake_case plural (Task -> tasks, OrderItem -> order_items) */
    const TABLE = '';
    /** validation rules checked by save() / create() / update(): ['title' => 'required|max:200'] (validate_rules() syntax) */
    const RULES = [];
    /** mass assignment: columns create() / fill() / update() accept ([] — all except GUARDED) */
    const FILLABLE = [];
    /** mass assignment: columns create() / fill() / update() never accept (used when FILLABLE is empty) */
    const GUARDED = ['id'];
    /** fill created_at / updated_at (unix seconds) on insert / update — only the ones the model declares as properties */
    const TIMESTAMPS = true;
    /** delete() sets deleted_at instead of removing the row; queries and relations skip trashed rows */
    const SOFT_DELETES = false;
    const CREATED_AT = 'created_at';
    const UPDATED_AT = 'updated_at';
    const DELETED_AT = 'deleted_at';

    /** the time timestamps and soft deletes write (unix seconds); 0 — time(). Set it in tests for stable output */
    public static int $now = 0;

    public int $id = 0;

    /** @var array<string, mixed> relations loaded by with() / load() / $model->relation (name -> list<Model> | ?Model) */
    protected array $relations = [];

    /** @var array<string, string> field -> message, from the last validate() / save() */
    protected array $validationErrors = [];

    /** set while a relation method is called only to read its definition (eager loading) */
    private static bool $describing = false;
    /** @var list<string> kind (many|one|belongs), related class, foreign key, other key — set by the relation method */
    private static array $spec = [];

    /** new Task(title: 'Buy milk') — not saved until save(); named arguments are trusted code (FILLABLE does not apply) */
    public function __construct(...$attributes)
    {
        $this->forceFill($attributes);
    }

    public static function table(): string
    {
        if (static::TABLE !== '') {
            return static::TABLE;
        }
        return self::plural(static::snakeName());
    }

    /** English plural of a snake_case name, as table names use it: task -> tasks, category -> categories, box -> boxes */
    public static function plural(string $snake): string
    {
        return match (true) {
            str_ends_with($snake, 'y') && !preg_match('/[aeiou]y$/', $snake) => substr($snake, 0, -1) . 'ies',
            (bool)preg_match('/(s|x|z|ch|sh)$/', $snake) => $snake . 'es',
            default => $snake . 's',
        };
    }

    /** short class name in snake_case: OrderItem -> order_item */
    public static function snakeName(): string
    {
        $short = substr((string)strrchr('\\' . static::class, '\\'), 1);
        return strtolower((string)preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $short));
    }

    /** column that points at this model from another table: Project -> project_id */
    public static function foreignKey(): string
    {
        return static::snakeName() . '_id';
    }

    public static function query(): ModelQuery
    {
        return new ModelQuery(static::class, db()->from(static::table()));
    }

    /** soft deletes: a query that also returns trashed rows */
    public static function withTrashed(): ModelQuery
    {
        return static::query()->withTrashed();
    }

    /** soft deletes: a query that returns only trashed rows */
    public static function onlyTrashed(): ModelQuery
    {
        return static::query()->onlyTrashed();
    }

    public static function usesSoftDeletes(): bool
    {
        return static::SOFT_DELETES;
    }

    /** the timestamp column $col (CREATED_AT / UPDATED_AT) is filled: TIMESTAMPS is on and the model declares it */
    public static function usesTimestamp(string $col): bool
    {
        return static::TIMESTAMPS && property_exists(static::class, $col);
    }

    /** the current time for timestamps and soft deletes (Model::$now when set) */
    public static function freshTimestamp(): int
    {
        return self::$now !== 0 ? self::$now : time();
    }

    /** @return list<static> */
    public static function all(): array
    {
        return static::query()->get();
    }

    public static function find(int|string $id): ?static
    {
        return static::query()->where('id', $id)->first();
    }

    /** 404 if not found */
    public static function findOrFail(int|string $id): static
    {
        return static::find($id) ?? throw new HttpError('Not found', 404);
    }

    public static function where(string|array $col, mixed $op = null, mixed $val = "\0phpn:none"): ModelQuery
    {
        return static::query()->where($col, $op, $val);
    }

    public static function latest(string $col = 'id'): ModelQuery
    {
        return static::query()->latest($col);
    }

    public static function count(): int
    {
        return static::query()->count();
    }

    /** eager loading: Project::with('tasks', 'brief')->get() — one query per relation; 'tasks.project' nests */
    public static function with(string ...$relations): ModelQuery
    {
        return static::query()->with(...$relations);
    }

    /** Task::paginate(page: 2, perPage: 20) — see ModelQuery::paginate() */
    public static function paginate(int $page = 1, int $perPage = 20): Paginator
    {
        return static::query()->paginate($page, $perPage);
    }

    /**
     * Task::create(title: 'Buy milk') or Task::create($r->all()) — inserts and returns the saved model.
     * Only FILLABLE (not GUARDED) columns are taken; RULES are checked first (HttpError 422 on failure).
     */
    public static function create(...$data): static
    {
        if (count($data) === 1 && isset($data[0]) && is_array($data[0])) {
            $data = $data[0];
        }
        return static::insert(static::fillable($data));
    }

    /** create() with columns set by the code (e.g. a relation's foreign key) that FILLABLE does not filter */
    public static function createWith(array $forced, array $data): static
    {
        return static::insert($forced + static::fillable($data));
    }

    /** inserts $data as is (no mass-assignment filter) after checking RULES; columns not given keep their database defaults */
    protected static function insert(array $data): static
    {
        $cls = static::class;
        $m = new $cls();
        $m->forceFill($data);
        if (!$m->validate()) {
            throw HttpError::validation($m->validationErrors);
        }
        $row = [];
        foreach ($data as $k => $v) {
            if (property_exists($m, $k) && !in_array($k, ['relations', 'validationErrors'], true)) {
                $row[$k] = $m->$k; // cast to the property type
            }
        }
        if (($row['id'] ?? 0) === 0) {
            unset($row['id']); // id given only when it was forced (or made fillable)
        }
        foreach ([static::CREATED_AT, static::UPDATED_AT] as $col) {
            if (static::usesTimestamp($col) && ($row[$col] ?? null) === null) {
                $row[$col] = static::freshTimestamp();
            }
        }
        return static::hydrate(db()->from(static::table())->create($row));
    }

    /** the part of $data that mass assignment may set: FILLABLE keys, or every key except GUARDED */
    public static function fillable(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (!is_string($k)) {
                continue;
            }
            if (static::FILLABLE ? in_array($k, static::FILLABLE, true) : !in_array($k, static::GUARDED, true)) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /** row (array) -> model; unknown columns are ignored, values are cast to the property types */
    public static function hydrate(array $row): static
    {
        $cls = static::class;
        $m = new $cls();
        return $m->forceFill($row);
    }

    /** mass assignment (e.g. request data): only FILLABLE / not GUARDED columns are set */
    public function fill(array $data): static
    {
        return $this->forceFill(static::fillable($data));
    }

    /** sets the columns without the FILLABLE / GUARDED filter (unknown keys are still ignored) */
    public function forceFill(array $data): static
    {
        foreach ($data as $k => $v) {
            if (!is_string($k) || $k === 'relations' || $k === 'validationErrors' || !property_exists($this, $k)) {
                continue;
            }
            $cur = $this->$k;
            $this->$k = match (true) {
                $v === null => $v,
                is_bool($cur) => (bool)$v,
                is_int($cur) => (int)$v,
                is_float($cur) => (float)$v,
                is_string($cur) => is_array($v) ? json_encode($v) : (string)$v,
                is_array($cur) => is_array($v) ? $v : (json_decode((string)$v, true) ?? []),
                default => $v,
            };
        }
        return $this;
    }

    /** insert (id = 0) or update; RULES are checked first (HttpError 422); returns $this with fresh values from the database */
    public function save(): static
    {
        if (!$this->validate()) {
            throw HttpError::validation($this->validationErrors);
        }
        $now = static::freshTimestamp();
        if (static::usesTimestamp(static::UPDATED_AT)) {
            $this->{static::UPDATED_AT} = $now;
        }
        if ($this->id === 0 && static::usesTimestamp(static::CREATED_AT) && $this->{static::CREATED_AT} === null) {
            $this->{static::CREATED_AT} = $now;
        }
        $data = $this->attributes();
        unset($data['id']);
        $q = db()->from(static::table());
        if ($this->id === 0) {
            return $this->forceFill($q->create($data));
        }
        $q->update($this->id, $data);
        return $this;
    }

    /** $task->update(done: true) or $task->update($r->all()) — fill() (FILLABLE / GUARDED) + save() */
    public function update(...$data): static
    {
        if (count($data) === 1 && isset($data[0]) && is_array($data[0])) {
            $data = $data[0];
        }
        return $this->fill($data)->save();
    }

    /** checks RULES against the current values without throwing; the messages are in errors() */
    public function validate(): bool
    {
        if (!static::RULES) {
            $this->validationErrors = [];
            return true;
        }
        [, $errors] = validate_rules($this->attributes(), static::RULES);
        $this->validationErrors = $errors;
        return !$errors;
    }

    /** @return array<string, string> field -> message from the last validate() / save() ([] — valid) */
    public function errors(): array
    {
        return $this->validationErrors;
    }

    /** deletes the row; with SOFT_DELETES only sets deleted_at (see forceDelete()) */
    public function delete(): bool
    {
        if ($this->id === 0) {
            return false;
        }
        if (!static::usesSoftDeletes()) {
            return db()->from(static::table())->delete($this->id) > 0;
        }
        $set = [static::DELETED_AT => static::freshTimestamp()];
        if (static::usesTimestamp(static::UPDATED_AT)) {
            $set[static::UPDATED_AT] = $set[static::DELETED_AT];
        }
        $this->forceFill($set);
        return db()->from(static::table())->update($this->id, $set) > 0;
    }

    /** removes the row even with SOFT_DELETES */
    public function forceDelete(): bool
    {
        return $this->id !== 0 && db()->from(static::table())->delete($this->id) > 0;
    }

    /** soft deletes: clears deleted_at */
    public function restore(): bool
    {
        if ($this->id === 0 || !static::usesSoftDeletes()) {
            return false;
        }
        $set = [static::DELETED_AT => null];
        if (static::usesTimestamp(static::UPDATED_AT)) {
            $set[static::UPDATED_AT] = static::freshTimestamp();
        }
        $this->forceFill($set);
        return db()->from(static::table())->update($this->id, $set) > 0;
    }

    /** soft deletes: deleted_at is set (false when the model does not declare the property) */
    public function trashed(): bool
    {
        $col = static::DELETED_AT;
        return static::usesSoftDeletes() && property_exists($this, $col) && $this->$col !== null;
    }

    /** reload from the database */
    public function refresh(): static
    {
        $row = db()->from(static::table())->find($this->id);
        return $row !== null ? $this->forceFill($row) : $this;
    }

    // ---- relations (called from the model's own methods) ----

    /**
     * one-to-many: rows of $related whose $foreignKey (default: project_id for Project) equals this id.
     *   public function tasks(): ModelQuery { return $this->hasMany(Task::class); }
     *   $project->tasks()->where('done', false)->get();   $project->tasks()->create(title: 'x');
     * Conditions chained inside the relation method (->where(...), ->latest()) also apply to eager loading.
     */
    protected function hasMany(string $related, string $foreignKey = '', string $localKey = 'id'): ModelQuery
    {
        $fk = $foreignKey !== '' ? $foreignKey : static::foreignKey();
        $q = new ModelQuery($related, db()->from($related::table()));
        if (self::$describing) {
            self::$spec = ['many', $related, $fk, $localKey];
            return $q; // without the key condition: the eager loader adds whereIn()
        }
        return $q->where($fk, $this->$localKey)->withDefaults([$fk => $this->$localKey]);
    }

    /**
     * one-to-one: the first row of $related whose $foreignKey equals this id (null if none).
     *   public function profile(): ?Profile { return $this->hasOne(Profile::class); }
     */
    protected function hasOne(string $related, string $foreignKey = '', string $localKey = 'id'): ?Model
    {
        if (self::$describing) {
            self::$spec = ['one', $related, $foreignKey !== '' ? $foreignKey : static::foreignKey(), $localKey];
            return null;
        }
        return $this->hasMany($related, $foreignKey, $localKey)->first();
    }

    /**
     * inverse of hasMany / hasOne: the $related row whose $ownerKey equals this model's $foreignKey
     * (default: project_id for Project); null if the key is empty or the row is missing.
     *   public function project(): ?Project { return $this->belongsTo(Project::class); }
     */
    protected function belongsTo(string $related, string $foreignKey = '', string $ownerKey = 'id'): ?Model
    {
        $fk = $foreignKey !== '' ? $foreignKey : $related::foreignKey();
        if (self::$describing) {
            self::$spec = ['belongs', $related, $fk, $ownerKey];
            return null;
        }
        $val = $this->$fk;
        if ($val === null || $val === 0 || $val === '') {
            return null;
        }
        $q = new ModelQuery($related, db()->from($related::table()));
        return $q->where($ownerKey, $val)->first();
    }

    /**
     * many-to-many through a pivot table: rows of $related linked to this model by $table
     * (default: both model names in snake_case, alphabetical — Post + Tag -> post_tag, with post_id and tag_id).
     *   public function tags(): ModelQuery { return $this->belongsToMany(Tag::class); }
     *   public function roles(): ModelQuery { return $this->belongsToMany(Role::class)->withPivot('level')->withTimestamps(); }
     *   $post->tags;  Post::with('tags')->get();  $post->tags[0]->pivot->level;
     *   $post->tags()->attach([1, 2]);  ->detach(3);  ->sync([1, 3]);  ->toggle([2]);  ->updateExistingPivot(1, ['level' => 2]);
     */
    protected function belongsToMany(string $related, string $table = '', string $foreignPivotKey = '', string $relatedPivotKey = '',
        string $parentKey = 'id', string $relatedKey = 'id'): ModelQuery
    {
        if ($table === '') {
            $names = [static::snakeName(), $related::snakeName()];
            sort($names);
            $table = implode('_', $names);
        }
        $fpk = $foreignPivotKey !== '' ? $foreignPivotKey : static::foreignKey();
        $rpk = $relatedPivotKey !== '' ? $relatedPivotKey : $related::foreignKey();
        $rt = $related::table();
        $parent = self::$describing ? null : $this->$parentKey;
        $base = db()->from($rt)->join($table, "$table.$rpk", '=', "$rt.$relatedKey");
        $q = new ModelQuery($related, $base, [], [], 'without', new PivotRelation($table, $fpk, $rpk, $relatedKey, $parent));
        if (self::$describing) {
            self::$spec = ['pivot', $related, $fpk, $parentKey];
            return $q; // without the parent condition: the eager loader adds whereIn()
        }
        return $q->where("$table.$fpk", $parent);
    }

    // ---- loaded relations ----

    /** $project->tasks — the loaded relation; loaded now (one query) and kept if with()/load() did not load it */
    public function __get(string $name): mixed
    {
        if ($name === 'pivot' && !array_key_exists('pivot', $this->relations)) {
            return null; // ->pivot: only models loaded through belongsToMany have it
        }
        return $this->relation($name);
    }

    /** isset($project->brief) / $project->brief ?? ... — loads the relation if needed; false for non-relations */
    public function __isset(string $name): bool
    {
        if (!array_key_exists($name, $this->relations)) {
            if (self::describe($this, $name) === null) {
                return false;
            }
            self::loadRelations([$this], $name);
        }
        return isset($this->relations[$name]);
    }

    /** the relation $name: list<Model> for hasMany, ?Model for hasOne / belongsTo (loaded once, then cached) */
    public function relation(string $name): mixed
    {
        if (!array_key_exists($name, $this->relations)) {
            self::loadRelations([$this], $name);
        }
        return $this->relations[$name];
    }

    public function relationLoaded(string $name): bool
    {
        return array_key_exists($name, $this->relations);
    }

    public function setRelation(string $name, mixed $value): static
    {
        $this->relations[$name] = $value;
        return $this;
    }

    /** loaded relations: name -> list<Model> | ?Model */
    public function relations(): array
    {
        return $this->relations;
    }

    /** lazy eager loading: $project->load('tasks', 'brief') — (re)loads the relations; 'tasks.project' nests */
    public function load(string ...$relations): static
    {
        self::loadRelations([$this], ...$relations);
        return $this;
    }

    /**
     * loads relations for a list of models with one query per relation (WHERE key IN (...)):
     *   Model::loadRelations($projects, 'tasks', 'brief');   // 'tasks.project' — nested, relative to the tasks
     * @param list<Model> $models  all of the same class
     */
    public static function loadRelations(array $models, string ...$relations): array
    {
        if (!$models) {
            return $models;
        }
        foreach ($relations as $path) {
            $parts = explode('.', $path, 2);
            $name = $parts[0];
            $loaded = self::eagerLoad($models, $name);
            if (count($parts) === 2 && $loaded) {
                self::loadRelations($loaded, $parts[1]);
            }
        }
        return $models;
    }

    /**
     * the definition of relation $name, read by calling the method without running a query:
     * [kind, related class, foreign key, other key, ?ModelQuery (hasMany: the method's query without the key condition)]
     * null if there is no such method or it is not a relation
     */
    private static function describe(Model $model, string $name): ?array
    {
        if (!method_exists($model, $name)) {
            return null;
        }
        self::$describing = true;
        self::$spec = [];
        try {
            $q = $model->$name();
        } finally {
            self::$describing = false;
        }
        if (!self::$spec) {
            return null;
        }
        $d = self::$spec;
        $d[] = $q instanceof ModelQuery ? $q : null;
        return $d;
    }

    /** loads one relation into every model; returns the related models that were found */
    private static function eagerLoad(array $models, string $name): array
    {
        $first = $models[0];
        $d = self::describe($first, $name);
        if ($d === null) {
            throw new \RuntimeException(method_exists($first, $name)
                ? get_class($first) . '::' . $name . '() is not a relation (hasMany / hasOne / belongsTo)'
                : 'undefined relation ' . get_class($first) . '::' . $name . '()');
        }
        [$kind, $related, $fk, $key, $q] = $d;
        if ($kind === 'pivot') {
            return self::eagerLoadPivot($models, $name, $fk, $key, $q);
        }
        $own = $kind === 'belongs' ? $fk : $key;      // column of these models
        $their = $kind === 'belongs' ? $key : $fk;    // column of the related table
        $keys = [];
        foreach ($models as $m) {
            $v = $m->$own;
            if ($v !== null && $v !== 0 && $v !== '') {
                $keys[(string)$v] = $v;
            }
        }
        $found = [];
        if ($keys) {
            $base = $q ?? new ModelQuery($related, db()->from($related::table()));
            $found = $base->whereIn($their, array_values($keys))->get();
        }
        $by = [];
        foreach ($found as $r) {
            $by[(string)$r->$their][] = $r;
        }
        foreach ($models as $m) {
            $list = $by[(string)$m->$own] ?? [];
            $m->relations[$name] = $kind === 'many' ? $list : ($list[0] ?? null);
        }
        return $found;
    }

    /** belongsToMany: one joined query for all the models, grouped by the pivot's foreign key */
    private static function eagerLoadPivot(array $models, string $name, string $fk, string $key, ModelQuery $q): array
    {
        $keys = [];
        foreach ($models as $m) {
            $v = $m->$key;
            if ($v !== null && $v !== 0 && $v !== '') {
                $keys[(string)$v] = $v;
            }
        }
        $found = $keys ? $q->whereIn($q->pivotRelation()->table . '.' . $fk, array_values($keys))->get() : [];
        $by = [];
        foreach ($found as $r) {
            $pivot = $r->relations['pivot'];
            $by[(string)$pivot->attributes[$fk]][] = $r;
        }
        foreach ($models as $m) {
            $m->relations[$name] = $by[(string)$m->$key] ?? [];
        }
        return $found;
    }

    /** the columns: public properties without loaded relations (what save() writes) */
    public function attributes(): array
    {
        $a = get_object_vars($this);
        unset($a['relations'], $a['validationErrors']);
        return $a;
    }

    /** columns plus loaded relations (also what json_encode / API responses use) */
    public function toArray(): array
    {
        $a = $this->attributes();
        foreach ($this->relations as $name => $v) {
            if ($v instanceof Model || $v instanceof Pivot) {
                $a[$name] = $v->toArray();
            } elseif (is_array($v)) {
                $a[$name] = array_map(fn (Model $m) => $m->toArray(), $v);
            } else {
                $a[$name] = $v;
            }
        }
        return $a;
    }

    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }
}

/** Query builder that returns models: Task::where('done', false)->latest()->page(2)->get() */
final class ModelQuery
{
    /**
     * @param array<string, mixed> $defaults column values create() adds (set by hasMany: the foreign key)
     * @param list<string> $eager relations get() loads (with())
     */
    public function __construct(
        private string $model,
        private Query $q,
        private array $defaults = [],
        private array $eager = [],
        private string $trashed = 'without', // soft deletes: without | with | only trashed rows
        private ?PivotRelation $pivot = null, // belongsToMany: the pivot table
    ) {
    }

    private function wrap(Query $q): ModelQuery
    {
        return new ModelQuery($this->model, $q, $this->defaults, $this->eager, $this->trashed, $this->pivot);
    }

    public function withDefaults(array $defaults): ModelQuery
    {
        return new ModelQuery($this->model, $this->q, $defaults + $this->defaults, $this->eager, $this->trashed, $this->pivot);
    }

    /** eager loading: ->with('tasks', 'brief') — each relation is loaded with one extra query by get() / first() / paginate() */
    public function with(string ...$relations): ModelQuery
    {
        return new ModelQuery($this->model, $this->q, $this->defaults, array_values(array_unique(array_merge($this->eager, $relations))), $this->trashed, $this->pivot);
    }

    /** soft deletes: include trashed rows */
    public function withTrashed(): ModelQuery
    {
        return new ModelQuery($this->model, $this->q, $this->defaults, $this->eager, 'with', $this->pivot);
    }

    /** soft deletes: only trashed rows */
    public function onlyTrashed(): ModelQuery
    {
        return new ModelQuery($this->model, $this->q, $this->defaults, $this->eager, 'only', $this->pivot);
    }

    /** the query with the soft delete condition (added when the query runs, so withTrashed() can come anywhere in the chain) */
    private function scoped(): Query
    {
        $cls = $this->model;
        $q = $this->q;
        if ($this->pivot !== null) {
            $q = $q->select(...$this->pivot->columns($cls::table()));
        }
        if (!$cls::usesSoftDeletes() || $this->trashed === 'with') {
            return $q;
        }
        $col = $cls::DELETED_AT;
        return $this->trashed === 'only' ? $q->where($col, '!=', null) : $q->where($col, null);
    }

    /** a fetched row -> model (belongsToMany: the pivot_* columns become $model->pivot) */
    private function make(array $row): Model
    {
        $cls = $this->model;
        if ($this->pivot === null) {
            return $cls::hydrate($row);
        }
        $cols = [];
        $pivot = [];
        foreach ($row as $k => $v) {
            if (str_starts_with($k, 'pivot_')) {
                $pivot[substr($k, 6)] = $v;
            } else {
                $cols[$k] = $v;
            }
        }
        $m = $cls::hydrate($cols);
        $m->setRelation('pivot', new Pivot(db()->from($this->pivot->table)->castRow($pivot)));
        return $m;
    }

    // ---- many-to-many (belongsToMany) ----

    /** the pivot table definition of a belongsToMany query (null for other queries) */
    public function pivotRelation(): ?PivotRelation
    {
        return $this->pivot;
    }

    private function pivotOrFail(string $op, bool $parent = true): PivotRelation
    {
        if ($this->pivot === null || ($parent && $this->pivot->parentId === null)) {
            throw new \LogicException("$op(): only for a many-to-many relation of a model (\$post->tags()->$op(...))");
        }
        return $this->pivot;
    }

    /** extra pivot columns to read into ->pivot: ->withPivot('role', 'level') */
    public function withPivot(string ...$columns): ModelQuery
    {
        $p = clone $this->pivotOrFail('withPivot', false);
        $p->extra = array_values(array_unique(array_merge($p->extra, $columns)));
        return new ModelQuery($this->model, $this->q, $this->defaults, $this->eager, $this->trashed, $p);
    }

    /** the pivot has created_at / updated_at (unix seconds): attach() / updateExistingPivot() fill them, ->pivot has them */
    public function withTimestamps(): ModelQuery
    {
        $p = clone $this->pivotOrFail('withTimestamps', false);
        $p->timestamps = true;
        return new ModelQuery($this->model, $this->q, $this->defaults, $this->eager, $this->trashed, $p);
    }

    /** condition on a pivot column: ->wherePivot('role', 'admin') */
    public function wherePivot(string $col, mixed $op = null, mixed $val = "\0phpn:none"): ModelQuery
    {
        return $this->where($this->pivotOrFail('wherePivot', false)->table . '.' . $col, $op, $val);
    }

    /** ids (or models) -> [id => pivot attributes]: 3 | $tag | [1, 2] | [1 => ['role' => 'x'], 2] */
    private function pivotIds(mixed $ids): array
    {
        $rk = $this->pivot->relatedKey;
        if ($ids instanceof Model) {
            return [$ids->$rk => []];
        }
        if (!is_array($ids)) {
            return [$ids => []];
        }
        $out = [];
        foreach ($ids as $k => $v) {
            if (is_array($v)) {
                $out[$k] = $v;
            } elseif ($v instanceof Model) {
                $out[$v->$rk] = [];
            } else {
                $out[$v] = [];
            }
        }
        return $out;
    }

    /** the related ids linked now */
    private function pivotCurrent(PivotRelation $p): array
    {
        $out = [];
        foreach (db()->from($p->table)->where($p->foreignPivotKey, $p->parentId)->pluck($p->relatedPivotKey) as $v) {
            $out[] = is_string($v) && is_numeric($v) ? (int)$v : $v;
        }
        return $out;
    }

    /** links related rows: attach(3), attach([1, 2]), attach($tag), attach([1 => ['role' => 'x']]), attach(3, ['role' => 'x']) */
    public function attach(mixed $ids, array $attributes = []): void
    {
        $p = $this->pivotOrFail('attach');
        $rows = [];
        foreach ($this->pivotIds($ids) as $id => $attrs) {
            $row = [$p->foreignPivotKey => $p->parentId, $p->relatedPivotKey => $id] + $attrs + $attributes;
            if ($p->timestamps) {
                $now = Model::freshTimestamp();
                $row += ['created_at' => $now, 'updated_at' => $now];
            }
            $rows[] = $row;
        }
        if ($rows) {
            db()->from($p->table)->insert($rows);
        }
    }

    /** unlinks related rows (all when $ids is null); returns the number of pivot rows removed */
    public function detach(mixed $ids = null): int
    {
        $p = $this->pivotOrFail('detach');
        $q = db()->from($p->table)->where($p->foreignPivotKey, $p->parentId);
        if ($ids !== null) {
            $q = $q->whereIn($p->relatedPivotKey, array_keys($this->pivotIds($ids)));
        }
        return $q->delete();
    }

    /**
     * leaves exactly $ids linked (attributes per id: [1 => ['role' => 'x'], 2]);
     * returns ['attached' => [...], 'detached' => [...], 'updated' => [...]]
     */
    public function sync(mixed $ids, bool $detaching = true): array
    {
        $p = $this->pivotOrFail('sync');
        $current = $this->pivotCurrent($p);
        $wanted = $this->pivotIds($ids);
        $changes = ['attached' => [], 'detached' => [], 'updated' => []];
        if ($detaching) {
            foreach ($current as $id) {
                if (!array_key_exists($id, $wanted)) {
                    $changes['detached'][] = $id;
                }
            }
            if ($changes['detached']) {
                $this->detach($changes['detached']);
            }
        }
        $attach = [];
        foreach ($wanted as $id => $attrs) {
            if (!in_array($id, $current, true)) {
                $attach[$id] = $attrs;
                $changes['attached'][] = $id;
            } elseif ($attrs && $this->updateExistingPivot($id, $attrs) > 0) {
                $changes['updated'][] = $id;
            }
        }
        if ($attach) {
            $this->attach($attach);
        }
        return $changes;
    }

    /** sync() that only adds (and updates attributes), never unlinks */
    public function syncWithoutDetaching(mixed $ids): array
    {
        return $this->sync($ids, false);
    }

    /** unlinks the given ids that are linked, links the others; returns ['attached' => [...], 'detached' => [...]] */
    public function toggle(mixed $ids): array
    {
        $p = $this->pivotOrFail('toggle');
        $current = $this->pivotCurrent($p);
        $changes = ['attached' => [], 'detached' => []];
        $attach = [];
        foreach ($this->pivotIds($ids) as $id => $attrs) {
            if (in_array($id, $current, true)) {
                $changes['detached'][] = $id;
            } else {
                $attach[$id] = $attrs;
                $changes['attached'][] = $id;
            }
        }
        if ($changes['detached']) {
            $this->detach($changes['detached']);
        }
        if ($attach) {
            $this->attach($attach);
        }
        return $changes;
    }

    /** changes pivot columns of one link: updateExistingPivot(3, ['role' => 'owner']); returns the number of rows changed */
    public function updateExistingPivot(mixed $id, array $attributes): int
    {
        $p = $this->pivotOrFail('updateExistingPivot');
        if ($p->timestamps && !array_key_exists('updated_at', $attributes)) {
            $attributes['updated_at'] = Model::freshTimestamp();
        }
        $id = array_key_first($this->pivotIds($id));
        return db()->from($p->table)->where($p->foreignPivotKey, $p->parentId)->where($p->relatedPivotKey, $id)->update($attributes);
    }

    /** inserts a model with the query's defaults: $project->tasks()->create(title: 'x') sets project_id */
    public function create(...$data): Model
    {
        if (count($data) === 1 && isset($data[0]) && is_array($data[0])) {
            $data = $data[0];
        }
        $cls = $this->model;
        $m = $cls::createWith($this->defaults, $data);
        if ($this->pivot !== null && $this->pivot->parentId !== null) {
            $this->attach($m); // $post->tags()->create(name: 'x') also links it
        }
        return $m;
    }

    public function where(string|array $col, mixed $op = null, mixed $val = "\0phpn:none"): ModelQuery
    {
        return $this->wrap($this->q->where($col, $op, $val));
    }

    /** whereIn('id', [1, 2, 3]); an empty list matches nothing */
    public function whereIn(string $col, array $values): ModelQuery
    {
        return $this->wrap($this->q->whereIn($col, $values));
    }

    public function search(string $col, string $text): ModelQuery
    {
        return $this->wrap($this->q->search($col, $text));
    }

    public function orderBy(string $col, string $dir = 'asc'): ModelQuery
    {
        return $this->wrap($this->q->orderBy($col, $dir));
    }

    public function latest(string $col = 'id'): ModelQuery
    {
        return $this->wrap($this->q->latest($col));
    }

    public function oldest(string $col = 'id'): ModelQuery
    {
        return $this->wrap($this->q->oldest($col));
    }

    public function limit(int $n, int $offset = 0): ModelQuery
    {
        return $this->wrap($this->q->limit($n, $offset));
    }

    public function page(int $n, int $per = 20): ModelQuery
    {
        return $this->wrap($this->q->page($n, $per));
    }

    /** @return list<Model> */
    public function get(): array
    {
        $cls = $this->model;
        $out = [];
        foreach ($this->scoped()->all() as $row) {
            $out[] = $this->make($row);
        }
        if ($this->eager && $out) {
            Model::loadRelations($out, ...$this->eager);
        }
        return $out;
    }

    /**
     * one page of models plus the total: Task::latest()->paginate(page: 2, perPage: 20)
     * -> Paginator, JSON {"data": [...], "page": 2, "perPage": 20, "total": 45, "lastPage": 3}
     * Two queries (COUNT + the page); page < 1 is page 1; a page after the last one has empty data.
     */
    public function paginate(int $page = 1, int $perPage = 20): Paginator
    {
        $page = max(1, $page);
        $perPage = max(1, $perPage);
        $total = $this->scoped()->count();
        $data = $total > ($page - 1) * $perPage ? $this->page($page, $perPage)->get() : [];
        return new Paginator($data, $page, $perPage, $total);
    }

    public function all(): array
    {
        return $this->get();
    }

    public function first(): ?Model
    {
        $row = $this->scoped()->first();
        if ($row === null) {
            return null;
        }
        $m = $this->make($row);
        if ($this->eager) {
            Model::loadRelations([$m], ...$this->eager);
        }
        return $m;
    }

    /** Project::with('tasks')->find(3) */
    public function find(int|string $id): ?Model
    {
        return $this->where('id', $id)->first();
    }

    /** 404 if not found */
    public function findOrFail(int|string $id): Model
    {
        return $this->find($id) ?? throw new HttpError('Not found', 404);
    }

    public function count(): int
    {
        return $this->scoped()->count();
    }

    public function exists(): bool
    {
        return $this->scoped()->exists();
    }

    /**
     * where(...)->update(done: true), update(['done' => true]) or update(3, done: true) (by id);
     * also sets updated_at when the model has timestamps; returns the number of changed rows
     */
    public function update(...$data): int
    {
        $q = $this;
        if (count($data) === 1 && isset($data[0]) && is_array($data[0])) {
            $data = $data[0];
        } elseif (isset($data[0])) {
            $q = $this->where('id', $data[0]);
            $data = isset($data[1]) && is_array($data[1]) ? $data[1] : array_filter($data, fn ($k) => is_string($k), ARRAY_FILTER_USE_KEY);
        }
        $cls = $this->model;
        $col = $cls::UPDATED_AT;
        if ($data && $cls::usesTimestamp($col) && !array_key_exists($col, $data)) {
            $data[$col] = $cls::freshTimestamp();
        }
        return $q->scoped()->update($data);
    }

    /** deletes the matching rows; with SOFT_DELETES sets their deleted_at (see forceDelete()) */
    public function delete(): int
    {
        $cls = $this->model;
        if (!$cls::usesSoftDeletes()) {
            return $this->q->delete();
        }
        $col = $cls::DELETED_AT;
        return $this->update([$col => $cls::freshTimestamp()]);
    }

    /** removes the matching rows even with SOFT_DELETES (trashed rows only after withTrashed() / onlyTrashed()) */
    public function forceDelete(): int
    {
        return $this->scoped()->delete();
    }

    /** soft deletes: clears deleted_at of the matching trashed rows: Task::onlyTrashed()->where(...)->restore() */
    public function restore(): int
    {
        $cls = $this->model;
        if (!$cls::usesSoftDeletes()) {
            return 0;
        }
        $col = $cls::DELETED_AT;
        return $this->onlyTrashed()->update([$col => null]);
    }

    public function pluck(string $col): array
    {
        return $this->scoped()->pluck($col);
    }
}

/** the pivot table of a belongsToMany relation (see Model::belongsToMany()) */
final class PivotRelation
{
    /** @var list<string> extra pivot columns (withPivot()) */
    public array $extra = [];
    public bool $timestamps = false;

    public function __construct(
        public string $table,
        public string $foreignPivotKey,
        public string $relatedPivotKey,
        public string $relatedKey,
        public mixed $parentId = null,
    ) {
    }

    /** the select list: related columns + pivot_* */
    public function columns(string $relatedTable): array
    {
        $cols = ["$relatedTable.*"];
        $pivot = array_merge([$this->foreignPivotKey, $this->relatedPivotKey], $this->extra, $this->timestamps ? ['created_at', 'updated_at'] : []);
        foreach (array_unique($pivot) as $c) {
            $cols[] = "{$this->table}.$c as pivot_$c";
        }
        return $cols;
    }
}

/** $tag->pivot of a model loaded through belongsToMany: the pivot row's columns ($tag->pivot->role) */
final class Pivot implements \JsonSerializable
{
    public function __construct(public array $attributes = [])
    {
    }

    public function __get(string $name): mixed
    {
        return $this->attributes[$name] ?? null;
    }

    public function __isset(string $name): bool
    {
        return isset($this->attributes[$name]);
    }

    public function toArray(): array
    {
        return $this->attributes;
    }

    public function jsonSerialize(): mixed
    {
        return $this->attributes;
    }
}

/**
 * one page of results: Task::latest()->paginate(page: 2, perPage: 20), db()->tasks->paginate(2)
 * JSON (a controller can return it): {"data": [...], "page": 2, "perPage": 20, "total": 45, "lastPage": 3}
 */
final class Paginator implements \JsonSerializable
{
    public int $lastPage;

    /** @param list<mixed> $data models (ModelQuery) or rows (Query) of this page */
    public function __construct(public array $data, public int $page, public int $perPage, public int $total)
    {
        $this->lastPage = max(1, (int)ceil($total / max(1, $perPage)));
    }

    public function hasMore(): bool
    {
        return $this->page < $this->lastPage;
    }

    /** items on this page */
    public function count(): int
    {
        return count($this->data);
    }

    public function toArray(): array
    {
        $data = [];
        foreach ($this->data as $item) {
            $data[] = $item instanceof Model ? $item->toArray() : $item;
        }
        return ['data' => $data, 'page' => $this->page, 'perPage' => $this->perPage, 'total' => $this->total, 'lastPage' => $this->lastPage];
    }

    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }
}

/** one schema change; files in database/migrations/ run in name order, each only once */
abstract class Migration
{
    abstract public function up(Db $db): void;

    public function down(Db $db): void
    {
    }
}

final class Migrator
{
    /** @var array<string, \Closure(): Migration> name -> factory (filled by the project bootstrap) */
    public static array $migrations = [];

    /** runs pending migrations; returns the names that ran */
    public static function migrate(Db $db): array
    {
        if (!self::$migrations) {
            return [];
        }
        $done = self::applied($db);
        $batch = (int)($db->sql('SELECT MAX(batch) AS b FROM migrations')[0]['b'] ?? 0) + 1;
        $ran = [];
        $names = array_keys(self::$migrations);
        sort($names);
        foreach ($names as $name) {
            if (isset($done[$name])) {
                continue;
            }
            $prev = Schema::$db;
            Schema::$db = $db; // Schema::create() ... inside up() runs on this connection
            try {
                Db::transaction(function (Db $db) use ($name, $batch) {
                    (self::$migrations[$name])()->up($db);
                    $db->sql('INSERT INTO migrations (name, batch) VALUES (?, ?)', [$name, $batch]);
                }, $db);
            } catch (\Throwable $e) {
                Schema::$db = $prev;
                throw new \RuntimeException("migration $name failed: " . $e->getMessage(), 0, $e);
            }
            Schema::$db = $prev;
            $ran[] = $name;
        }
        return $ran;
    }

    /** undoes the last batch; returns the names that were rolled back */
    public static function rollback(Db $db): array
    {
        self::applied($db);
        $rows = $db->sql('SELECT name FROM migrations WHERE batch = (SELECT MAX(batch) FROM migrations) ORDER BY name DESC');
        $out = [];
        $prev = Schema::$db;
        Schema::$db = $db;
        try {
            foreach ($rows as $r) {
                $name = $r['name'];
                Db::transaction(function (Db $db) use ($name) {
                    if (isset(self::$migrations[$name])) {
                        (self::$migrations[$name])()->down($db);
                    }
                    $db->sql('DELETE FROM migrations WHERE name = ?', [$name]);
                }, $db);
                $out[] = $name;
            }
        } finally {
            Schema::$db = $prev;
        }
        return $out;
    }

    /**
     * every known migration (registered files and names recorded in the database), in run order
     * @return list<array{name: string, batch: ?int, file: bool}> batch null = pending; file false = file is missing
     */
    public static function status(Db $db): array
    {
        $done = self::applied($db);
        $names = array_unique(array_merge(array_keys(self::$migrations), array_keys($done)));
        sort($names);
        $out = [];
        foreach ($names as $name) {
            $out[] = ['name' => $name, 'batch' => $done[$name] ?? null, 'file' => isset(self::$migrations[$name])];
        }
        return $out;
    }

    /** @return array<string, int> applied migration -> batch */
    public static function applied(Db $db): array
    {
        $db->pdo->exec('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(255) PRIMARY KEY, batch INTEGER NOT NULL, ran BIGINT NOT NULL DEFAULT '
            . match ($db->driver) {
                'pgsql' => '(EXTRACT(EPOCH FROM CURRENT_TIMESTAMP)::BIGINT)',
                'mysql' => '(UNIX_TIMESTAMP())',
                default => "(strftime('%s','now'))",
            } . ')');
        $out = [];
        foreach ($db->sql('SELECT name, batch FROM migrations') as $r) {
            $out[$r['name']] = (int)$r['batch'];
        }
        return $out;
    }
}
