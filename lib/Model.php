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
// Through and polymorphic relations (Model::morphMap(['post' => Post::class]) — *_type stores 'post' instead of the class):
//   public function posts(): ModelQuery { return $this->hasManyThrough(Post::class, User::class); }      // users.country_id, posts.user_id
//   public function owner(): ?Owner { return $this->hasOneThrough(Owner::class, Car::class); }
//   public function comments(): ModelQuery { return $this->morphMany(Comment::class, 'commentable'); }   // commentable_type / _id
//   public function image(): ?Image { return $this->morphOne(Image::class, 'imageable'); }
//   public function commentable(): ?Model { return $this->morphTo(); }                                   // Comment::with('commentable')
//   public function tags(): ModelQuery { return $this->morphToMany(Tag::class, 'taggable'); }           // pivot taggables
//   public function posts(): ModelQuery { return $this->morphedByMany(Post::class, 'taggable'); }       // (in Tag)
//
// Factories (database/factories/PostFactory.php, lib/Factory.php): Post::factory()->count(3)->has(Comment::factory()->count(2))->create();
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
use Phpn\Web\Expression;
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
    /** columns left out of toArray() / JSON responses: const HIDDEN = ['password'] */
    const HIDDEN = [];
    /**
     * attribute casts applied when values are read from the database or filled in:
     *   const CASTS = ['meta' => 'array', 'paid' => 'bool', 'price' => 'decimal:2', 'at' => 'datetime', 'seen' => 'timestamp'];
     * array / json, bool, int, float, string, decimal:<places> (a string like "9.50"), date ('Y-m-d'), datetime
     * ('Y-m-d H:i:s', or datetime:<format>), timestamp (unix seconds); dates are UTC strings for now
     */
    const CASTS = [];
    /** accessors added to toArray() / JSON: const APPENDS = ['full_name'] (reads getFullNameAttribute()) */
    const APPENDS = [];
    /** observer classes registered when the model is first used: const OBSERVERS = [PostObserver::class] */
    const OBSERVERS = [];

    /** the time timestamps and soft deletes write (unix seconds); 0 — time(). Set it in tests for stable output */
    public static int $now = 0;

    public int $id = 0;

    /** @var array<string, mixed> relations loaded by with() / load() / $model->relation (name -> list<Model> | ?Model) */
    protected array $relations = [];

    /** @var array<string, string> field -> message, from the last validate() / save() */
    protected array $validationErrors = [];

    /** @var array<string, array<string, list<callable>>> model class -> event -> listeners (creating, created, ...) */
    private static array $listeners = [];
    /** @var array<string, array<string, \Closure>> model class -> global scope name -> fn (ModelQuery $q) */
    private static array $scopes = [];
    /** @var array<string, true> classes whose booted() ran */
    private static array $bootedClasses = [];
    /** Model::withoutEvents(): listeners are not called */
    private static bool $muted = false;
    /** @var array<string, array<string, string>> class -> column -> mutator method (setXAttribute) */
    private static array $mutators = [];

    /** set while a relation method is called only to read its definition (eager loading) */
    private static bool $describing = false;
    /** kind (many|one|belongs|pivot|through|morphTo), related class, foreign key, other key, extra — set by the relation method */
    private static array $spec = [];
    /** the relation being described (morphTo() without a name uses it) */
    private static string $describingName = '';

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
        static::bootIfNotBooted();
        return new ModelQuery(static::class, db()->from(static::table()));
    }

    // ---- boot, events, global scopes ----

    /**
     * runs once per model class before its first query / save: register events and global scopes here.
     *   protected static function booted(): void
     *   {
     *       static::creating(fn (Post $p) => $p->slug = slug($p->title));
     *       static::addGlobalScope('published', fn (ModelQuery $q) => $q->where('published', true));
     *   }
     */
    protected static function booted(): void
    {
    }

    public static function bootIfNotBooted(): void
    {
        $cls = static::class;
        if (isset(self::$bootedClasses[$cls])) {
            return;
        }
        self::$bootedClasses[$cls] = true;
        foreach (static::OBSERVERS as $o) {
            static::observe($o);
        }
        if (method_exists($cls, 'bootBroadcastsEvents')) {
            $cls::bootBroadcastsEvents(); // use Phpn\Broadcasting\BroadcastsEvents (lib/Broadcast.php)
        }
        static::booted();
    }

    /** adds a listener: Post::listen('created', fn (Post $p) => ...) (or the shortcuts creating(), created(), ...) */
    public static function listen(string $event, callable $fn): void
    {
        self::$listeners[static::class][$event][] = $fn;
    }

    /** before an insert; return false to cancel it */
    public static function creating(callable $fn): void
    {
        static::listen('creating', $fn);
    }

    public static function created(callable $fn): void
    {
        static::listen('created', $fn);
    }

    /** before an update of an existing row; return false to cancel it */
    public static function updating(callable $fn): void
    {
        static::listen('updating', $fn);
    }

    public static function updated(callable $fn): void
    {
        static::listen('updated', $fn);
    }

    /** before every insert / update; return false to cancel it */
    public static function saving(callable $fn): void
    {
        static::listen('saving', $fn);
    }

    public static function saved(callable $fn): void
    {
        static::listen('saved', $fn);
    }

    /** before delete() / forceDelete(); return false to cancel it */
    public static function deleting(callable $fn): void
    {
        static::listen('deleting', $fn);
    }

    public static function deleted(callable $fn): void
    {
        static::listen('deleted', $fn);
    }

    public static function restoring(callable $fn): void
    {
        static::listen('restoring', $fn);
    }

    public static function restored(callable $fn): void
    {
        static::listen('restored', $fn);
    }

    /** an observer: an object (or class name) whose methods are named after the events: created(Post $p), deleting(Post $p) ... */
    public static function observe(string|object $observer): void
    {
        $o = is_string($observer) ? new $observer() : $observer;
        foreach (['creating', 'created', 'updating', 'updated', 'saving', 'saved', 'deleting', 'deleted', 'restoring', 'restored'] as $event) {
            if (method_exists($o, $event)) {
                static::listen($event, fn (Model $m) => $o->$event($m));
            }
        }
    }

    /** removes the listeners of this model (tests) */
    public static function flushEventListeners(): void
    {
        unset(self::$listeners[static::class]);
    }

    /** runs $fn with model events turned off (e.g. seeding); returns what $fn returns */
    public static function withoutEvents(\Closure $fn): mixed
    {
        $prev = self::$muted;
        self::$muted = true;
        try {
            return $fn();
        } finally {
            self::$muted = $prev;
        }
    }

    /** calls the listeners of $event; false when one of them returned false (the operation is cancelled) */
    protected function fireModelEvent(string $event): bool
    {
        static::bootIfNotBooted();
        if (self::$muted) {
            return true;
        }
        foreach (self::$listeners[static::class][$event] ?? [] as $fn) {
            if ($fn($this) === false) {
                return false;
            }
        }
        return true;
    }

    /** a condition added to every query of this model: addGlobalScope('active', fn (ModelQuery $q) => $q->where('active', true)) */
    public static function addGlobalScope(string $name, \Closure $fn): void
    {
        self::$scopes[static::class][$name] = $fn;
    }

    /** @return array<string, \Closure> the global scopes of this model */
    public static function globalScopes(): array
    {
        static::bootIfNotBooted();
        return self::$scopes[static::class] ?? [];
    }

    /** query methods and local scopes called statically: Post::published(), Post::whereNull('x'), Post::orderBy('title') */
    public static function __callStatic(string $name, array $args): mixed
    {
        return static::query()->$name(...$args);
    }

    // ---- casts, accessors, mutators ----

    /** a value converted for the CASTS type $cast (database / input -> PHP) */
    public static function castValue(string $cast, mixed $v): mixed
    {
        if ($v === null) {
            return null;
        }
        [$type, $arg] = str_contains($cast, ':') ? explode(':', $cast, 2) : [$cast, ''];
        return match (strtolower($type)) {
            'array', 'json', 'object', 'collection' => is_string($v) ? (json_decode($v, true) ?? []) : (array)$v,
            'bool', 'boolean' => is_string($v) && !is_numeric($v) ? in_array(strtolower($v), ['t', 'true', 'y', 'yes', 'on'], true) : (bool)$v,
            'int', 'integer' => (int)$v,
            'float', 'double', 'real' => (float)$v,
            'string' => is_array($v) ? (string)json_encode($v) : (string)$v,
            'decimal' => number_format((float)$v, (int)($arg !== '' ? $arg : 2), '.', ''),
            'timestamp' => is_numeric($v) ? (int)$v : (int)strtotime((string)$v),
            'date' => static::castDateTime($v, 'Y-m-d'),
            'datetime', 'immutable_datetime' => static::castDateTime($v, $arg !== '' ? $arg : 'Y-m-d H:i:s'),
            default => $v,
        };
    }

    /**
     * date / datetime casts: unix seconds or a date string -> a UTC string in $format.
     * TODO: return a DateTimeImmutable once DateTime is available in the runtime (override this in a model meanwhile)
     */
    protected static function castDateTime(mixed $v, string $format): mixed
    {
        if (is_int($v) || (is_string($v) && ctype_digit($v))) {
            return gmdate($format, (int)$v);
        }
        $t = strtotime((string)$v);
        return $t === false ? $v : gmdate($format, $t);
    }

    /** column -> setter method (setTitleAttribute) of this class */
    private static function mutatorMap(): array
    {
        $cls = static::class;
        if (!isset(self::$mutators[$cls])) {
            $map = [];
            foreach (get_class_methods($cls) as $m) {
                if (strlen($m) > 12 && str_starts_with($m, 'set') && str_ends_with($m, 'Attribute')) {
                    $map[strtolower((string)preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', substr($m, 3, -9)))] = $m;
                }
            }
            self::$mutators[$cls] = $map;
        }
        return self::$mutators[$cls];
    }

    /** snake_case -> the accessor method name: full_name -> getFullNameAttribute */
    private static function accessorName(string $key): string
    {
        return 'get' . str_replace(' ', '', ucwords(str_replace('_', ' ', $key))) . 'Attribute';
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

    /**
     * the model's factory (database/factories/PostFactory.php, see lib/Factory.php):
     *   Post::factory()->count(3)->create();   Post::factory(3)->make();   Post::factory(['title' => 'x'])->create();
     */
    public static function factory(int|array|null $count = null, array $state = []): Factory
    {
        $f = static::newFactory() ?? Factory::factoryForModel(static::class);
        if (is_array($count)) {
            [$state, $count] = [$count, null];
        }
        if ($count !== null) {
            $f = $f->count($count);
        }
        return $state ? $f->state($state) : $f;
    }

    /** override to use a factory that does not follow the naming convention: return OtherFactory::new(); */
    protected static function newFactory(): ?Factory
    {
        return null;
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
        $before = $m->attributes();
        if (!$m->fireModelEvent('saving') || !$m->fireModelEvent('creating')) {
            return $m; // cancelled by a listener: not saved (id stays 0)
        }
        $row = [];
        foreach ($m->attributes() as $k => $v) {
            // the given columns, plus the ones a creating / saving listener changed
            if (array_key_exists($k, $data) || $v !== $before[$k]) {
                $row[$k] = $v;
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
        $saved = static::hydrate(db()->from(static::table())->create($row));
        $saved->fireModelEvent('created');
        $saved->fireModelEvent('saved');
        return $saved;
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
        foreach ($row as $k => $v) {
            if (is_string($k) && str_ends_with($k, '_count') && !property_exists($m, $k)) {
                $m->relations[$k] = (int)$v; // withCount('posts'): $user->posts_count (not a column, never saved)
            }
        }
        return $m->setAttributes($row, false);
    }

    /** mass assignment (e.g. request data): only FILLABLE / not GUARDED columns are set */
    public function fill(array $data): static
    {
        return $this->forceFill(static::fillable($data));
    }

    /** sets the columns without the FILLABLE / GUARDED filter (unknown keys are still ignored) */
    public function forceFill(array $data): static
    {
        return $this->setAttributes($data, true);
    }

    /** sets the columns from $data (database rows: $mutate = false — setXAttribute() mutators are for input only) */
    protected function setAttributes(array $data, bool $mutate): static
    {
        $mutators = $mutate ? static::mutatorMap() : [];
        foreach ($data as $k => $v) {
            if (!is_string($k) || $k === 'relations' || $k === 'validationErrors' || !property_exists($this, $k)) {
                continue;
            }
            if (isset($mutators[$k])) {
                $v = $this->{$mutators[$k]}($v); // setTitleAttribute($value) returns the value to store
            }
            if (isset(static::CASTS[$k])) {
                $v = static::castValue(static::CASTS[$k], $v);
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
        $creating = $this->id === 0;
        if (!$this->fireModelEvent('saving') || !$this->fireModelEvent($creating ? 'creating' : 'updating')) {
            return $this; // cancelled by a listener
        }
        $data = $this->attributes();
        unset($data['id']);
        $q = db()->from(static::table());
        if ($creating) {
            $this->setAttributes($q->create($data), false);
        } else {
            $q->update($this->id, $data);
        }
        $this->fireModelEvent($creating ? 'created' : 'updated');
        $this->fireModelEvent('saved');
        return $this;
    }

    /** adds to a column and saves it at once (UPDATE ... SET views = views + 1): $post->increment('views') */
    public function increment(string $col, int|float $amount = 1, array $extra = []): int
    {
        if ($this->id === 0) {
            return 0;
        }
        $n = static::query()->withTrashed()->where('id', $this->id)->increment($col, $amount, $extra);
        $row = db()->from(static::table())->select($col, ...array_keys($extra), ...(static::usesTimestamp(static::UPDATED_AT) ? [static::UPDATED_AT] : []))->find($this->id);
        if ($row !== null) {
            $this->setAttributes($row, false);
        }
        return $n;
    }

    public function decrement(string $col, int|float $amount = 1, array $extra = []): int
    {
        return $this->increment($col, -$amount, $extra);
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
        if ($this->id === 0 || !$this->fireModelEvent('deleting')) {
            return false;
        }
        if (!static::usesSoftDeletes()) {
            $ok = db()->from(static::table())->delete($this->id) > 0;
        } else {
            $set = [static::DELETED_AT => static::freshTimestamp()];
            if (static::usesTimestamp(static::UPDATED_AT)) {
                $set[static::UPDATED_AT] = $set[static::DELETED_AT];
            }
            $this->setAttributes($set, false);
            $ok = db()->from(static::table())->update($this->id, $set) > 0;
        }
        if ($ok) {
            $this->fireModelEvent('deleted');
        }
        return $ok;
    }

    /** removes the row even with SOFT_DELETES */
    public function forceDelete(): bool
    {
        if ($this->id === 0 || !$this->fireModelEvent('deleting')) {
            return false;
        }
        $ok = db()->from(static::table())->delete($this->id) > 0;
        if ($ok) {
            $this->fireModelEvent('deleted');
        }
        return $ok;
    }

    /** soft deletes: clears deleted_at */
    public function restore(): bool
    {
        if ($this->id === 0 || !static::usesSoftDeletes() || !$this->fireModelEvent('restoring')) {
            return false;
        }
        $set = [static::DELETED_AT => null];
        if (static::usesTimestamp(static::UPDATED_AT)) {
            $set[static::UPDATED_AT] = static::freshTimestamp();
        }
        $this->setAttributes($set, false);
        $ok = db()->from(static::table())->update($this->id, $set) > 0;
        if ($ok) {
            $this->fireModelEvent('restored');
        }
        return $ok;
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
        return $row !== null ? $this->setAttributes($row, false) : $this;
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
            self::$spec = ['many', $related, $fk, $localKey, []];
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
            self::$spec = ['one', $related, $foreignKey !== '' ? $foreignKey : static::foreignKey(), $localKey, []];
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
            self::$spec = ['belongs', $related, $fk, $ownerKey, []];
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
        return $this->pivotQuery($related, new PivotRelation($table, $fpk, $rpk, $relatedKey), $parentKey);
    }

    /** the query of a pivot relation (belongsToMany, morphToMany, morphedByMany) */
    private function pivotQuery(string $related, PivotRelation $p, string $parentKey): ModelQuery
    {
        $rt = $related::table();
        $p->parentId = self::$describing ? null : $this->$parentKey;
        $base = db()->from($rt)->join($p->table, "{$p->table}.{$p->relatedPivotKey}", '=', "$rt.{$p->relatedKey}");
        if ($p->morphType !== '') {
            $base = $base->where("{$p->table}.{$p->morphType}", $p->morphClass);
        }
        $q = new ModelQuery($related, $base, [], [], 'without', $p);
        if (self::$describing) {
            self::$spec = ['pivot', $related, $p->foreignPivotKey, $parentKey, []];
            return $q; // without the parent condition: the eager loader adds whereIn()
        }
        return $q->where("{$p->table}.{$p->foreignPivotKey}", $p->parentId)->relationBase();
    }

    /**
     * has-many-through: rows of $related reached through an intermediate model.
     * Country -> users.country_id -> posts.user_id:
     *   public function posts(): ModelQuery { return $this->hasManyThrough(Post::class, User::class); }
     * $firstKey: the column of the $through table that points here (default country_id);
     * $secondKey: the column of the $related table that points at $through (default user_id);
     * $localKey: this model's column, $secondLocalKey: the $through table's column (both default id).
     */
    protected function hasManyThrough(string $related, string $through, string $firstKey = '', string $secondKey = '',
        string $localKey = 'id', string $secondLocalKey = 'id'): ModelQuery
    {
        $fk = $firstKey !== '' ? $firstKey : static::foreignKey();
        $sk = $secondKey !== '' ? $secondKey : $through::foreignKey();
        $tt = $through::table();
        $rt = $related::table();
        $base = db()->from($rt)->join($tt, "$tt.$secondLocalKey", '=', "$rt.$sk")->select("$rt.*", "$tt.$fk as phpn_through_key");
        if ($through::usesSoftDeletes()) {
            $base = $base->where($tt . '.' . $through::DELETED_AT, null);
        }
        $q = new ModelQuery($related, $base);
        if (self::$describing) {
            self::$spec = ['through', $related, "$tt.$fk", $localKey, ['one' => false]];
            return $q;
        }
        return $q->where("$tt.$fk", $this->$localKey)->relationBase();
    }

    /**
     * has-one-through: the first row of $related reached through an intermediate model (null if none).
     * Mechanic -> cars.mechanic_id -> owners.car_id:
     *   public function carOwner(): ?Owner { return $this->hasOneThrough(Owner::class, Car::class); }
     */
    protected function hasOneThrough(string $related, string $through, string $firstKey = '', string $secondKey = '',
        string $localKey = 'id', string $secondLocalKey = 'id'): ?Model
    {
        $q = $this->hasManyThrough($related, $through, $firstKey, $secondKey, $localKey, $secondLocalKey);
        if (self::$describing) {
            self::$spec[4] = ['one' => true, 'query' => $q];
            return null;
        }
        return $q->first();
    }

    // ---- polymorphic relations ----

    /** @var array<string, string> morph alias -> model class (Model::morphMap()) */
    private static array $morphMap = [];

    /**
     * names stored in *_type columns instead of class names:
     *   Model::morphMap(['post' => Post::class, 'video' => Video::class]);
     * returns the whole map; $merge = false replaces it
     */
    public static function morphMap(?array $map = null, bool $merge = true): array
    {
        if ($map !== null) {
            self::$morphMap = $merge ? $map + self::$morphMap : $map;
        }
        return self::$morphMap;
    }

    /** the model class of a *_type value: a morph map alias or a class name (null if unknown) */
    public static function getMorphedModel(string $alias): ?string
    {
        if (isset(self::$morphMap[$alias])) {
            return self::$morphMap[$alias];
        }
        $cls = ltrim($alias, '\\');
        return class_exists($cls) ? $cls : null;
    }

    /** what *_type columns store for this model: its morph map alias, otherwise the class name */
    public static function morphClass(): string
    {
        $alias = array_search(static::class, self::$morphMap, true);
        return $alias === false ? static::class : (string)$alias;
    }

    public function getMorphClass(): string
    {
        return static::morphClass();
    }

    /**
     * polymorphic one-to-many: rows of $related whose {$name}_type is this model's morph class and {$name}_id is this id.
     *   public function comments(): ModelQuery { return $this->morphMany(Comment::class, 'commentable'); }
     *   $post->comments()->create(body: 'x');   // sets commentable_type and commentable_id
     */
    protected function morphMany(string $related, string $name, string $type = '', string $id = '', string $localKey = 'id'): ModelQuery
    {
        $type = $type !== '' ? $type : "{$name}_type";
        $id = $id !== '' ? $id : "{$name}_id";
        $q = (new ModelQuery($related, db()->from($related::table())))
            ->where($type, static::morphClass())->withDefaults([$type => static::morphClass()]);
        if (self::$describing) {
            self::$spec = ['many', $related, $id, $localKey, []];
            return $q;
        }
        return $q->where($id, $this->$localKey)->withDefaults([$id => $this->$localKey]);
    }

    /**
     * polymorphic one-to-one: the first row of $related with {$name}_type / {$name}_id pointing here (null if none).
     *   public function image(): ?Image { return $this->morphOne(Image::class, 'imageable'); }
     */
    protected function morphOne(string $related, string $name, string $type = '', string $id = '', string $localKey = 'id'): ?Model
    {
        $q = $this->morphMany($related, $name, $type, $id, $localKey);
        if (self::$describing) {
            self::$spec = ['one', $related, self::$spec[2], $localKey, ['query' => $q]];
            return null;
        }
        return $q->first();
    }

    /**
     * the owner of a polymorphic relation: the model named by {$name}_type with the key {$name}_id (null if empty).
     *   public function commentable(): ?Model { return $this->morphTo(); }        // name: the method's name
     *   Comment::with('commentable')->get();   // one query per type
     */
    protected function morphTo(string $name = '', string $type = '', string $id = '', string $ownerKey = 'id'): ?Model
    {
        if ($name === '') {
            $name = self::$describing ? self::$describingName : (string)((new \Exception())->getTrace()[1]['function'] ?? '');
        }
        $type = $type !== '' ? $type : "{$name}_type";
        $id = $id !== '' ? $id : "{$name}_id";
        if (self::$describing) {
            self::$spec = ['morphTo', '', $id, $ownerKey, ['type' => $type]];
            return null;
        }
        $alias = $this->$type;
        $val = $this->$id;
        if ($alias === null || $alias === '' || $val === null || $val === 0 || $val === '') {
            return null;
        }
        $cls = self::getMorphedModel((string)$alias) ?? throw new \RuntimeException("morphTo: unknown model type '$alias' (Model::morphMap())");
        return $cls::query()->where($ownerKey, $val)->first();
    }

    /**
     * polymorphic many-to-many: rows of $related linked through the pivot {plural $name} ({$name}_id, {$name}_type, tag_id).
     *   public function tags(): ModelQuery { return $this->morphToMany(Tag::class, 'taggable'); }   // pivot taggables
     *   $post->tags()->attach([1, 2]);   ->detach(), ->sync() ... as belongsToMany (taggable_type is filled)
     */
    protected function morphToMany(string $related, string $name, string $table = '', string $foreignPivotKey = '',
        string $relatedPivotKey = '', string $parentKey = 'id', string $relatedKey = 'id'): ModelQuery
    {
        $p = new PivotRelation($table !== '' ? $table : self::plural($name),
            $foreignPivotKey !== '' ? $foreignPivotKey : "{$name}_id",
            $relatedPivotKey !== '' ? $relatedPivotKey : $related::foreignKey(), $relatedKey);
        $p->morphType = "{$name}_type";
        $p->morphClass = static::morphClass();
        return $this->pivotQuery($related, $p, $parentKey);
    }

    /**
     * inverse of morphToMany: the $related models of one type linked to this model.
     *   Tag: public function posts(): ModelQuery { return $this->morphedByMany(Post::class, 'taggable'); }
     */
    protected function morphedByMany(string $related, string $name, string $table = '', string $foreignPivotKey = '',
        string $relatedPivotKey = '', string $parentKey = 'id', string $relatedKey = 'id'): ModelQuery
    {
        $p = new PivotRelation($table !== '' ? $table : self::plural($name),
            $foreignPivotKey !== '' ? $foreignPivotKey : static::foreignKey(),
            $relatedPivotKey !== '' ? $relatedPivotKey : "{$name}_id", $relatedKey);
        $p->morphType = "{$name}_type";
        $p->morphClass = $related::morphClass();
        return $this->pivotQuery($related, $p, $parentKey);
    }

    // ---- loaded relations ----

    /** $project->tasks — the loaded relation; loaded now (one query) and kept if with()/load() did not load it */
    public function __get(string $name): mixed
    {
        if ($name === 'pivot' && !array_key_exists('pivot', $this->relations)) {
            return null; // ->pivot: only models loaded through belongsToMany have it
        }
        $accessor = self::accessorName($name);
        if (method_exists($this, $accessor)) {
            return $this->$accessor(); // $user->full_name -> getFullNameAttribute()
        }
        return $this->relation($name);
    }

    /** isset($project->brief) / $project->brief ?? ... — loads the relation if needed; false for non-relations */
    public function __isset(string $name): bool
    {
        if (method_exists($this, self::accessorName($name))) {
            return $this->__get($name) !== null;
        }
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
        // models of different classes (e.g. the owners of a morphTo relation): loaded per class
        $groups = [];
        foreach ($models as $m) {
            $groups[get_class($m)][] = $m;
        }
        foreach ($groups as $group) {
            foreach ($relations as $path) {
                $parts = explode('.', $path, 2);
                $name = $parts[0];
                $loaded = self::eagerLoad($group, $name);
                if (count($parts) === 2 && $loaded) {
                    self::loadRelations($loaded, $parts[1]);
                }
            }
        }
        return $models;
    }

    /**
     * the definition of relation $name, read by calling the method without running a query:
     * [kind, related class, foreign key, other key, extra, ?ModelQuery (the method's query without the key condition)]
     * null if there is no such method or it is not a relation
     */
    private static function describe(Model $model, string $name): ?array
    {
        if (!method_exists($model, $name)) {
            return null;
        }
        self::$describing = true;
        self::$describingName = $name;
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
        $d[] = $q instanceof ModelQuery ? $q : ($d[4]['query'] ?? null);
        return $d;
    }

    /**
     * the query of relation $name with this model's key condition and the column values create() needs
     * (hasMany / hasOne / morphMany / morphOne: the foreign key and type; pivot relations: attach() works);
     * null for belongsTo / morphTo / through relations. Used by factories (->has()).
     */
    public function relationQuery(string $name): ?ModelQuery
    {
        $d = self::describe($this, $name);
        if ($d === null) {
            throw new \RuntimeException('undefined relation ' . static::class . '::' . $name . '()');
        }
        [$kind, $related, $fk, $key] = $d;
        if ($kind === 'many' || $kind === 'pivot') {
            return $this->$name();
        }
        if ($kind === 'one') {
            $q = $d[5] ?? new ModelQuery($related, db()->from($related::table()));
            return $q->where($fk, $this->$key)->withDefaults([$fk => $this->$key]);
        }
        return null;
    }

    /**
     * the definition of relation $name for factories: ['kind' => many|one|belongs|pivot|through|morphTo,
     * 'related' => class, 'foreignKey' => ..., 'key' => ..., 'type' => morph type column (morphTo)]; null if not a relation
     */
    public static function relationInfo(string $name): ?array
    {
        $cls = static::class;
        $d = self::describe(new $cls(), $name);
        if ($d === null) {
            return null;
        }
        return ['kind' => $d[0], 'related' => $d[1], 'foreignKey' => $d[2], 'key' => $d[3], 'type' => $d[4]['type'] ?? '', 'query' => $d[5] ?? null];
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
        [$kind, $related, $fk, $key, $extra, $q] = $d;
        if ($kind === 'pivot') {
            return self::eagerLoadPivot($models, $name, $fk, $key, $q);
        }
        if ($kind === 'morphTo') {
            return self::eagerLoadMorphTo($models, $name, $extra['type'], $fk, $key);
        }
        $own = $kind === 'belongs' ? $fk : $key;      // column of these models
        $their = $kind === 'belongs' ? $key : $fk;    // column of the related table
        $keys = self::keysOf($models, $own);
        $found = [];
        $by = [];
        if ($kind === 'through') {
            if ($keys) {
                [$found, $by] = $q->whereIn($their, $keys)->getGrouped('phpn_through_key');
            }
        } else {
            if ($keys) {
                $base = $q ?? new ModelQuery($related, db()->from($related::table()));
                $found = $base->whereIn($their, $keys)->get();
            }
            foreach ($found as $r) {
                $by[(string)$r->$their][] = $r;
            }
        }
        $single = $kind === 'one' || $kind === 'belongs' || ($kind === 'through' && $extra['one']);
        foreach ($models as $m) {
            $list = $by[(string)$m->$own] ?? [];
            $m->relations[$name] = $single ? ($list[0] ?? null) : $list;
        }
        return $found;
    }

    /** the distinct non-empty values of column $col */
    private static function keysOf(array $models, string $col): array
    {
        $keys = [];
        foreach ($models as $m) {
            $v = $m->$col;
            if ($v !== null && $v !== 0 && $v !== '') {
                $keys[(string)$v] = $v;
            }
        }
        return array_values($keys);
    }

    /** morphTo: one query per owner type (WHERE key IN (...)) */
    private static function eagerLoadMorphTo(array $models, string $name, string $typeCol, string $idCol, string $ownerKey): array
    {
        $byType = [];
        foreach ($models as $m) {
            $t = $m->$typeCol;
            if ($t !== null && $t !== '') {
                $byType[(string)$t][] = $m;
            }
        }
        $found = [];
        $owners = [];
        foreach ($byType as $alias => $group) {
            $alias = (string)$alias;
            $cls = self::getMorphedModel($alias) ?? throw new \RuntimeException("morphTo: unknown model type '$alias' (Model::morphMap())");
            $keys = self::keysOf($group, $idCol);
            foreach ($keys ? $cls::query()->whereIn($ownerKey, $keys)->get() : [] as $o) {
                $owners[$alias][(string)$o->$ownerKey] = $o;
                $found[] = $o;
            }
        }
        foreach ($models as $m) {
            $m->relations[$name] = $owners[(string)$m->$typeCol][(string)$m->$idCol] ?? null;
        }
        return $found;
    }

    /** belongsToMany: one joined query for all the models, grouped by the pivot's foreign key */
    private static function eagerLoadPivot(array $models, string $name, string $fk, string $key, ModelQuery $q): array
    {
        $keys = self::keysOf($models, $key);
        $found = $keys ? $q->whereIn($q->pivotRelation()->table . '.' . $fk, $keys)->get() : [];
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
        foreach (static::HIDDEN as $h) {
            unset($a[$h]);
        }
        foreach (static::APPENDS as $name) {
            $a[$name] = $this->__get($name);
        }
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

    /** a local scope / global scope / when() closure got this query: methods change it instead of returning a copy */
    private bool $inPlace = false;
    /** global scopes left out: names, or ['*'] for all (withoutGlobalScope / withoutGlobalScopes) */
    private array $withoutScopes = [];
    /** the relation's own conditions (the first N): later OR conditions are grouped so they cannot bypass them */
    private int $baseWheres = 0;

    private function wrap(Query $q): ModelQuery
    {
        $c = $this->inPlace ? $this : clone $this;
        $c->q = $q;
        return $c;
    }

    /** the query builder underneath (rows instead of models) */
    public function toBase(): Query
    {
        return $this->scoped();
    }

    /** runs $fn (a scope or a when() closure) on this query in place; the closure may also return a query */
    public function apply(\Closure $fn, array $args = []): ModelQuery
    {
        $c = clone $this;
        $c->inPlace = true;
        $r = $fn($c, ...$args);
        $out = $r instanceof ModelQuery ? $r : $c;
        $out->inPlace = $this->inPlace;
        if ($this->inPlace && $out !== $this) {
            $this->q = $out->q;
            $this->eager = $out->eager;
            $this->trashed = $out->trashed;
            $this->withoutScopes = $out->withoutScopes;
            return $this;
        }
        return $out;
    }

    /**
     * query builder methods not defined here (whereNull, orderByDesc, join, groupBy, selectRaw, lockForUpdate, ...)
     * and local scopes: Post::published() / ->published() call Post::scopePublished(ModelQuery $q, ...$args)
     */
    public function __call(string $name, array $args): mixed
    {
        $cls = $this->model;
        $scope = 'scope' . ucfirst($name);
        if (method_exists($cls, $scope)) {
            $m = new $cls();
            return $this->apply(fn (ModelQuery $q, ...$a) => $m->$scope($q, ...$a), $args);
        }
        if (!method_exists($this->q, $name)) {
            throw new \BadMethodCallException('Call to undefined method ' . $cls . '::' . $name . '() (not a query method or a scope: ' . $scope . '())');
        }
        if (in_array($name, ['toSql', 'getBindings', 'aggregate', 'sum', 'avg', 'average', 'min', 'max', 'doesntExist', 'orderColumns',
            'compileSelect', 'getTable', 'getConnection', 'hasColumns', 'insert', 'insertOrIgnore', 'insertGetId', 'truncate', 'castRow', 'col'], true)) {
            return $this->scoped()->$name(...$args); // runs now: with the soft delete condition and global scopes
        }
        $r = $this->q->$name(...$args);
        return $r instanceof Query ? $this->wrap($r) : $r;
    }

    /** when($value, fn (ModelQuery $q) => ...): the closure runs only for a truthy $value */
    public function when(mixed $value, \Closure $fn, ?\Closure $otherwise = null): ModelQuery
    {
        if ($value) {
            return $this->apply($fn, [$value]);
        }
        return $otherwise !== null ? $this->apply($otherwise, [$value]) : $this;
    }

    public function unless(mixed $value, \Closure $fn, ?\Closure $otherwise = null): ModelQuery
    {
        return $this->when(!$value, $fn, $otherwise);
    }

    /** leaves out a global scope (Model::addGlobalScope) by name */
    public function withoutGlobalScope(string ...$names): ModelQuery
    {
        $c = $this->inPlace ? $this : clone $this;
        $c->withoutScopes = array_merge($c->withoutScopes, $names);
        return $c;
    }

    /** leaves out all global scopes (or the named ones) */
    public function withoutGlobalScopes(array $names = []): ModelQuery
    {
        return $this->withoutGlobalScope(...($names ?: ['*']));
    }

    public function withDefaults(array $defaults): ModelQuery
    {
        $c = $this->inPlace ? $this : clone $this;
        $c->defaults = $defaults + $this->defaults;
        $c->baseWheres = $c->q->whereCount();
        return $c;
    }

    /** @internal marks the conditions so far as the relation's own (see $baseWheres) */
    public function relationBase(): ModelQuery
    {
        $c = $this->inPlace ? $this : clone $this;
        $c->baseWheres = $c->q->whereCount();
        return $c;
    }

    /** column values create() adds (a relation's foreign key, a morph type) */
    public function getDefaults(): array
    {
        return $this->defaults;
    }

    /** the model class this query returns */
    public function getModel(): string
    {
        return $this->model;
    }

    /** eager loading: ->with('tasks', 'brief') — each relation is loaded with one extra query by get() / first() / paginate() */
    public function with(string ...$relations): ModelQuery
    {
        $c = $this->inPlace ? $this : clone $this;
        $c->eager = array_values(array_unique(array_merge($this->eager, $relations)));
        return $c;
    }

    /** soft deletes: include trashed rows */
    public function withTrashed(): ModelQuery
    {
        $c = $this->inPlace ? $this : clone $this;
        $c->trashed = 'with';
        return $c;
    }

    /** soft deletes: only trashed rows */
    public function onlyTrashed(): ModelQuery
    {
        $c = $this->inPlace ? $this : clone $this;
        $c->trashed = 'only';
        return $c;
    }

    /** the query with the soft delete condition (added when the query runs, so withTrashed() can come anywhere in the chain) */
    private function scoped(): Query
    {
        $cls = $this->model;
        $q = $this->q;
        if ($this->pivot !== null && !$q->hasColumns()) {
            $q = $q->select(...$this->pivot->columns($cls::table()));
        }
        $q = $q->groupWheresFrom($this->baseWheres);
        $scopes = in_array('*', $this->withoutScopes, true) ? [] : array_diff_key($cls::globalScopes(), array_flip($this->withoutScopes));
        if ($scopes || ($cls::usesSoftDeletes() && $this->trashed !== 'with')) {
            $q = $q->groupWheres(); // "a OR b" + a scope condition -> "(a OR b) AND ..."
        }
        foreach ($scopes as $fn) {
            $c = clone $this;
            $c->q = $q;
            $c->inPlace = true;
            $c->withoutScopes = ['*'];
            $r = $fn($c);
            $q = ($r instanceof ModelQuery ? $r : $c)->q;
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
        $c = clone $this;
        $c->pivot = $p;
        return $c;
    }

    /** the pivot has created_at / updated_at (unix seconds): attach() / updateExistingPivot() fill them, ->pivot has them */
    public function withTimestamps(): ModelQuery
    {
        $p = clone $this->pivotOrFail('withTimestamps', false);
        $p->timestamps = true;
        $c = clone $this;
        $c->pivot = $p;
        return $c;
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
        foreach ($p->rows()->pluck($p->relatedPivotKey) as $v) {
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
            if ($p->morphType !== '') {
                $row[$p->morphType] = $p->morphClass;
            }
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
        $q = $p->rows();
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
        return $p->rows()->where($p->relatedPivotKey, $id)->update($attributes);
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

    /** where('done', false), where('price', '>', 10), where(['a' => 1]), where(fn (Query $q) => $q->where(...)->orWhere(...)) */
    public function where(string|array|\Closure|Expression $col, mixed $op = null, mixed $val = "\0phpn:none"): ModelQuery
    {
        return $this->wrap($this->q->where($col, $op, $val));
    }

    public function orWhere(string|array|\Closure|Expression $col, mixed $op = null, mixed $val = "\0phpn:none"): ModelQuery
    {
        return $this->wrap($this->q->orWhere($col, $op, $val));
    }

    /** whereIn('id', [1, 2, 3]); an empty list matches nothing; a query: IN (subquery) */
    public function whereIn(string|Expression $col, array|Query|ModelQuery|\Closure $values): ModelQuery
    {
        return $this->wrap($this->q->whereIn($col, $values instanceof ModelQuery ? $values->toBase() : $values));
    }

    public function whereNotIn(string|Expression $col, array|Query|ModelQuery|\Closure $values): ModelQuery
    {
        return $this->wrap($this->q->whereNotIn($col, $values instanceof ModelQuery ? $values->toBase() : $values));
    }

    public function search(string $col, string $text): ModelQuery
    {
        return $this->wrap($this->q->search($col, $text));
    }

    public function orderBy(string|Expression $col, string $dir = 'asc'): ModelQuery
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

    public function limit(int $n, int $offset = -1): ModelQuery
    {
        return $this->wrap($this->q->limit($n, $offset));
    }

    public function page(int $n, int $per = 20): ModelQuery
    {
        return $this->wrap($this->q->page($n, $per));
    }

    /**
     * rows with (or without) related rows: has('posts'), has('posts', '>=', 3), whereHas('posts', fn ($q) => $q->where('published', true)),
     * doesntHave('posts'), whereDoesntHave(...) — hasMany / hasOne / belongsTo / morphMany / morphOne relations (an EXISTS subquery)
     */
    public function whereHas(string $relation, ?\Closure $fn = null, string $op = '>=', int $count = 1): ModelQuery
    {
        $cls = $this->model;
        $info = $cls::relationInfo($relation);
        if ($info === null || !in_array($info['kind'], ['many', 'one', 'belongs'], true)) {
            throw new \LogicException("whereHas('$relation'): only for hasMany / hasOne / belongsTo / morphMany / morphOne relations");
        }
        $related = $info['related'];
        $rt = $related::table();
        $own = $this->q->getTable();
        $sub = $info['query'] ?? $related::query(); // the relation method's query: its conditions (morph type, where ...) apply
        if ($fn !== null) {
            $sub = $sub->apply($fn);
        }
        $sub = $info['kind'] === 'belongs'
            ? $sub->whereColumn("$rt.{$info['key']}", '=', "$own.{$info['foreignKey']}")
            : $sub->whereColumn("$rt.{$info['foreignKey']}", '=', "$own.{$info['key']}");
        $base = $sub->toBase();
        if ($op === '>=' && $count === 1) {
            return $this->wrap($this->q->whereExists($base));
        }
        if (($op === '<' && $count === 1) || ($op === '=' && $count === 0)) {
            return $this->wrap($this->q->whereNotExists($base));
        }
        if (!in_array($op, ['=', '<>', '!=', '<', '<=', '>', '>='], true)) {
            throw new \InvalidArgumentException("whereHas('$relation'): unknown operator $op");
        }
        $sub = $base->select(Db::raw('COUNT(*)'));
        return $this->wrap($this->q->whereRaw('(' . $sub->toSql() . ") $op ?", [...$sub->getBindings(), $count]));
    }

    public function has(string $relation, string $op = '>=', int $count = 1): ModelQuery
    {
        return $this->whereHas($relation, null, $op, $count);
    }

    public function doesntHave(string $relation): ModelQuery
    {
        return $this->whereHas($relation, null, '<', 1);
    }

    public function whereDoesntHave(string $relation, ?\Closure $fn = null): ModelQuery
    {
        return $this->whereHas($relation, $fn, '<', 1);
    }

    /** adds "<relation>_count" (a subquery) to every model: withCount('posts') — read it as $user->posts_count (kept with the relations, not saved) */
    public function withCount(string ...$relations): ModelQuery
    {
        $cls = $this->model;
        $q = $this->q->hasColumns() ? $this->q : $this->q->select($this->q->getTable() . '.*');
        foreach ($relations as $relation) {
            $info = $cls::relationInfo($relation);
            if ($info === null || !in_array($info['kind'], ['many', 'one'], true)) {
                throw new \LogicException("withCount('$relation'): only for hasMany / hasOne / morphMany relations");
            }
            $related = $info['related'];
            $rt = $related::table();
            $sub = ($info['query'] ?? $related::query())->whereColumn("$rt.{$info['foreignKey']}", '=', $this->q->getTable() . ".{$info['key']}");
            $q = $q->selectSub($sub->toBase()->select(Db::raw('COUNT(*)')), $relation . '_count');
        }
        return $this->wrap($q);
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
     * the models grouped by the fetched column $col (hasManyThrough eager loading: the through key)
     * @return array{0: list<Model>, 1: array<string, list<Model>>}
     */
    public function getGrouped(string $col): array
    {
        $out = [];
        $by = [];
        foreach ($this->scoped()->all() as $row) {
            $m = $this->make($row);
            $out[] = $m;
            $by[(string)($row[$col] ?? '')][] = $m;
        }
        if ($this->eager && $out) {
            Model::loadRelations($out, ...$this->eager);
        }
        return [$out, $by];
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
            return $this->scoped()->delete(); // global scopes apply; OR conditions stay inside the relation's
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

    /** values of one column: pluck('title'), pluck('title', 'id') */
    public function pluck(string $col, ?string $key = null): array
    {
        return $this->scoped()->pluck($col, $key);
    }

    /** one column of the first matching row */
    public function value(string $col): mixed
    {
        return $this->scoped()->value($col);
    }

    /** first() or a 404 HttpError */
    public function firstOrFail(): Model
    {
        return $this->first() ?? throw new HttpError('Not found', 404);
    }

    /** the first model with $col = $value: Post::query()->firstWhere('slug', 'hello') */
    public function firstWhere(string $col, mixed $op = null, mixed $val = "\0phpn:none"): ?Model
    {
        return $this->where($col, $op, $val)->first();
    }

    /** the first match of $attributes, or a new unsaved model with $attributes + $values */
    public function firstOrNew(array $attributes, array $values = []): Model
    {
        $m = $this->where($attributes)->first();
        if ($m !== null) {
            return $m;
        }
        $cls = $this->model;
        return (new $cls())->forceFill($this->defaults + $attributes + $values);
    }

    /** the first match of $attributes, or a model created with $attributes + $values */
    public function firstOrCreate(array $attributes, array $values = []): Model
    {
        $cls = $this->model;
        return $this->where($attributes)->first() ?? $cls::createWith($this->defaults + $attributes, $values);
    }

    /** updates the first match of $attributes with $values (save(): events, timestamps), or creates it */
    public function updateOrCreate(array $attributes, array $values = []): Model
    {
        $m = $this->where($attributes)->first();
        if ($m === null) {
            $cls = $this->model;
            return $cls::createWith($this->defaults + $attributes, $values);
        }
        return $m->forceFill($values)->save();
    }

    /** adds to a column of the matching rows (updated_at too when the model has timestamps): increment('views'), increment('stock', 5) */
    public function increment(string $col, int|float $amount = 1, array $extra = []): int
    {
        $cls = $this->model;
        if ($cls::usesTimestamp($cls::UPDATED_AT) && !array_key_exists($cls::UPDATED_AT, $extra)) {
            $extra[$cls::UPDATED_AT] = $cls::freshTimestamp();
        }
        return $this->scoped()->increment($col, $amount, $extra);
    }

    public function decrement(string $col, int|float $amount = 1, array $extra = []): int
    {
        return $this->increment($col, -$amount, $extra);
    }

    /** insert or update by a unique key (created_at / updated_at filled when the model has them); see Query::upsert() */
    public function upsert(array $rows, string|array $uniqueBy, ?array $update = null): int
    {
        $cls = $this->model;
        if ($rows && !array_is_list($rows)) {
            $rows = [$rows];
        }
        $now = $cls::freshTimestamp();
        foreach ($rows as $i => $row) {
            foreach ([$cls::CREATED_AT, $cls::UPDATED_AT] as $col) {
                if ($cls::usesTimestamp($col) && !array_key_exists($col, $row)) {
                    $rows[$i][$col] = $now;
                }
            }
        }
        if ($update === null && $rows) {
            $update = array_values(array_diff(array_keys($rows[0]), (array)$uniqueBy, [$cls::CREATED_AT]));
        }
        return $this->q->upsert($rows, $uniqueBy, $update);
    }

    /**
     * calls $fn with every $size models (ordered by id unless the query has an order) until it returns false:
     *   User::where('active', true)->chunk(200, function (array $users, int $page) { ... });
     */
    public function chunk(int $size, \Closure $fn): bool
    {
        $q = $this->q->hasOrders() ? $this : $this->orderBy($this->q->getTable() . '.id');
        for ($page = 1; ; $page++) {
            $models = $q->page($page, $size)->get();
            if (!$models) {
                return true;
            }
            if ($fn($models, $page) === false) {
                return false;
            }
            if (count($models) < $size) {
                return true;
            }
        }
    }

    /** chunk() by "WHERE id > last id": safe when $fn updates the column the query filters on */
    public function chunkById(int $size, \Closure $fn, string $col = 'id'): bool
    {
        $last = null;
        for ($page = 1; ; $page++) {
            $q = $this->reorder()->orderBy($col);
            if ($last !== null) {
                $q = $q->where($col, '>', $last);
            }
            $models = $q->limit($size)->get();
            if (!$models) {
                return true;
            }
            if ($fn($models, $page) === false) {
                return false;
            }
            $last = $models[count($models) - 1]->$col;
            if (count($models) < $size) {
                return true;
            }
        }
    }

    /** every model, one at a time, read $size per query: foreach (User::lazy() as $user) — keeps memory flat */
    public function lazy(int $size = 1000): \Generator
    {
        $q = $this->q->hasOrders() ? $this : $this->orderBy($this->q->getTable() . '.id');
        for ($page = 1; ; $page++) {
            $models = $q->page($page, $size)->get();
            foreach ($models as $m) {
                yield $m;
            }
            if (count($models) < $size) {
                return;
            }
        }
    }

    /** lazy() by id (see chunkById()) */
    public function lazyById(int $size = 1000, string $col = 'id'): \Generator
    {
        $last = null;
        while (true) {
            $q = $this->reorder()->orderBy($col);
            if ($last !== null) {
                $q = $q->where($col, '>', $last);
            }
            $models = $q->limit($size)->get();
            foreach ($models as $m) {
                yield $m;
            }
            if (count($models) < $size) {
                return;
            }
            $last = $models[count($models) - 1]->$col;
        }
    }

    /** calls $fn($model) for every model (read in chunks); stops when it returns false */
    public function each(\Closure $fn, int $size = 1000): bool
    {
        return $this->chunk($size, function (array $models) use ($fn) {
            foreach ($models as $m) {
                if ($fn($m) === false) {
                    return false;
                }
            }
            return true;
        });
    }

    /** keyset pagination of models: Post::latest()->cursorPaginate(20, $cursor) — see CursorPaginator */
    public function cursorPaginate(int $perPage = 20, ?string $cursor = null): CursorPaginator
    {
        return CursorPaginator::run($this, max(1, $perPage), $cursor, fn (ModelQuery $q) => $q->get());
    }
}

/** the pivot table of a belongsToMany relation (see Model::belongsToMany()) */
final class PivotRelation
{
    /** @var list<string> extra pivot columns (withPivot()) */
    public array $extra = [];
    public bool $timestamps = false;
    /** morphToMany / morphedByMany: the pivot's type column (taggable_type) and the value it must have */
    public string $morphType = '';
    public string $morphClass = '';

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
        $pivot = array_merge([$this->foreignPivotKey, $this->relatedPivotKey], $this->morphType !== '' ? [$this->morphType] : [], $this->extra, $this->timestamps ? ['created_at', 'updated_at'] : []);
        foreach (array_unique($pivot) as $c) {
            $cols[] = "{$this->table}.$c as pivot_$c";
        }
        return $cols;
    }

    /** the pivot rows of the parent model (with the morph type condition) */
    public function rows(): Query
    {
        $q = db()->from($this->table)->where($this->foreignPivotKey, $this->parentId);
        return $this->morphType !== '' ? $q->where($this->morphType, $this->morphClass) : $q;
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
    /** withLinks() / withPath(): the URL path the page links point at ('' — no links in the JSON) */
    public string $path = '';
    /** query parameters kept in the links (besides page) */
    public array $query = [];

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

    /** adds from / to / links (first, last, prev, next) to the JSON: ->withPath('/api/tasks', ['q' => 'x']) */
    public function withPath(string $path, array $query = []): static
    {
        $this->path = $path;
        unset($query['page']);
        $this->query = $query;
        return $this;
    }

    /** withPath() with the current request's path and query (on the server) */
    public function withLinks(): static
    {
        $r = RequestContext::$request;
        return $this->withPath($r !== null ? $r->path : '/', $r !== null ? $r->query : []);
    }

    /** the URL of page $n (null outside 1..lastPage) */
    public function url(int $n): ?string
    {
        if ($n < 1 || $n > $this->lastPage) {
            return null;
        }
        return ($this->path !== '' ? $this->path : '') . '?' . http_build_query($this->query + ['page' => $n]);
    }

    /** number of the first / last item on this page (0 when the page is empty) */
    public function from(): int
    {
        return $this->data ? ($this->page - 1) * $this->perPage + 1 : 0;
    }

    public function to(): int
    {
        return $this->data ? ($this->page - 1) * $this->perPage + count($this->data) : 0;
    }

    public function toArray(): array
    {
        $data = [];
        foreach ($this->data as $item) {
            $data[] = $item instanceof Model ? $item->toArray() : $item;
        }
        $out = ['data' => $data, 'page' => $this->page, 'perPage' => $this->perPage, 'total' => $this->total, 'lastPage' => $this->lastPage];
        if ($this->path !== '') {
            $out['from'] = $this->from();
            $out['to'] = $this->to();
            $out['links'] = ['first' => $this->url(1), 'last' => $this->url($this->lastPage), 'prev' => $this->url($this->page - 1), 'next' => $this->url($this->page + 1)];
        }
        return $out;
    }

    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }
}

/**
 * keyset ("cursor") pagination: Post::latest()->cursorPaginate(20, $r->query('cursor'))
 * JSON: {"data": [...], "perPage": 20, "nextCursor": "eyJ2Ijp...", "prevCursor": null, "hasMore": true}
 * No COUNT and no OFFSET: fast on big tables and stable while rows are added. The order comes from the query's
 * orderBy() columns (default: id); the last column should be unique (add ->orderBy('id') after a non-unique one).
 */
final class CursorPaginator implements \JsonSerializable
{
    public string $path = '';
    public array $query = [];

    public function __construct(public array $data, public int $perPage, public ?string $nextCursor, public ?string $prevCursor)
    {
    }

    /** @param Query|ModelQuery $q */
    public static function run(object $q, int $perPage, ?string $cursor, \Closure $fetch): CursorPaginator
    {
        if (!$q->hasOrders()) {
            $q = $q->orderBy('id');
        }
        $cols = $q->orderColumns(); // [sql, name, desc]
        $state = $cursor !== null && $cursor !== '' ? self::decode($cursor) : null;
        $prev = $state !== null && !empty($state['p']);
        if ($state !== null) {
            $vals = array_values((array)($state['v'] ?? []));
            if (count($vals) !== count($cols)) {
                throw new HttpError('Invalid cursor', 400);
            }
            // (a > x) OR (a = x AND b > y) ... — the direction flips for DESC columns and for "previous page"
            $or = [];
            $b = [];
            foreach ($cols as $i => [$sql, , $desc]) {
                $and = [];
                for ($j = 0; $j < $i; $j++) {
                    $and[] = $cols[$j][0] . ' = ?';
                    $b[] = $vals[$j];
                }
                $and[] = $sql . (($desc xor $prev) ? ' < ?' : ' > ?');
                $b[] = $vals[$i];
                $or[] = '(' . implode(' AND ', $and) . ')';
            }
            $q = $q->whereRaw('(' . implode(' OR ', $or) . ')', $b);
        }
        if ($prev) {
            $q = $q->reorder();
            foreach ($cols as [$sql, , $desc]) {
                $q = $q->orderByRaw($sql . ($desc ? ' ASC' : ' DESC'));
            }
        }
        $items = $fetch($q->limit($perPage + 1));
        $more = count($items) > $perPage;
        if ($more) {
            array_pop($items);
        }
        if ($prev) {
            $items = array_reverse($items);
        }
        $next = null;
        $back = null;
        if ($items) {
            if ($prev || $more) {
                $next = self::encode(self::keyOf($items[count($items) - 1], $cols), false);
            }
            if (($state !== null && !$prev) || ($prev && $more)) {
                $back = self::encode(self::keyOf($items[0], $cols), true);
            }
        }
        return new CursorPaginator($items, $perPage, $next, $back);
    }

    private static function keyOf(mixed $item, array $cols): array
    {
        $out = [];
        foreach ($cols as [, $name]) {
            $out[] = is_array($item) ? ($item[$name] ?? null) : $item->$name;
        }
        return $out;
    }

    private static function encode(array $values, bool $prev): string
    {
        return rtrim(strtr(base64_encode((string)json_encode(['v' => $values, 'p' => $prev])), '+/', '-_'), '=');
    }

    private static function decode(string $cursor): array
    {
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $state = $json === false ? null : json_decode($json, true);
        if (!is_array($state)) {
            throw new HttpError('Invalid cursor', 400);
        }
        return $state;
    }

    public function hasMore(): bool
    {
        return $this->nextCursor !== null;
    }

    public function count(): int
    {
        return count($this->data);
    }

    /** adds links (next, prev) to the JSON: ->withPath('/api/posts') */
    public function withPath(string $path, array $query = []): static
    {
        $this->path = $path;
        unset($query['cursor']);
        $this->query = $query;
        return $this;
    }

    public function withLinks(): static
    {
        $r = RequestContext::$request;
        return $this->withPath($r !== null ? $r->path : '/', $r !== null ? $r->query : []);
    }

    private function link(?string $cursor): ?string
    {
        return $cursor === null ? null : $this->path . '?' . http_build_query($this->query + ['cursor' => $cursor]);
    }

    public function toArray(): array
    {
        $data = [];
        foreach ($this->data as $item) {
            $data[] = $item instanceof Model ? $item->toArray() : $item;
        }
        $out = ['data' => $data, 'perPage' => $this->perPage, 'nextCursor' => $this->nextCursor, 'prevCursor' => $this->prevCursor, 'hasMore' => $this->hasMore()];
        if ($this->path !== '') {
            $out['links'] = ['prev' => $this->link($this->prevCursor), 'next' => $this->link($this->nextCursor)];
        }
        return $out;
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

    /**
     * runs pending migrations as one new batch ($step: every migration in its own batch, so rollback --step=1 undoes
     * exactly one); returns the names that ran
     */
    public static function migrate(Db $db, bool $step = false): array
    {
        if (!self::$migrations) {
            return [];
        }
        $done = self::applied($db);
        $batch = self::lastBatch($db) + 1;
        $ran = [];
        $names = array_keys(self::$migrations);
        sort($names);
        foreach ($names as $name) {
            if (isset($done[$name])) {
                continue;
            }
            self::runOne($db, $name, 'up', $batch);
            $ran[] = $name;
            if ($step) {
                $batch++;
            }
        }
        return $ran;
    }

    /**
     * undoes the last batch — or, with $step > 0, the last $step migrations — calling down() in reverse order;
     * returns the names that were rolled back
     */
    public static function rollback(Db $db, int $step = 0): array
    {
        self::applied($db);
        $rows = $step > 0
            ? $db->sql('SELECT name FROM migrations ORDER BY batch DESC, name DESC LIMIT ' . $step)
            : $db->sql('SELECT name FROM migrations WHERE batch = (SELECT MAX(batch) FROM migrations) ORDER BY name DESC');
        $out = [];
        foreach ($rows as $r) {
            self::runOne($db, (string)$r['name'], 'down');
            $out[] = (string)$r['name'];
        }
        return $out;
    }

    /** undoes every migration (newest first); returns the names */
    public static function reset(Db $db): array
    {
        self::applied($db);
        $out = [];
        foreach ($db->sql('SELECT name FROM migrations ORDER BY batch DESC, name DESC') as $r) {
            self::runOne($db, (string)$r['name'], 'down');
            $out[] = (string)$r['name'];
        }
        return $out;
    }

    /** reset() then migrate(): every down(), then every up() — unlike fresh(), which drops the tables without down() */
    public static function refresh(Db $db): array
    {
        self::reset($db);
        return self::migrate($db);
    }

    /** the highest batch number (0 — nothing ran) */
    public static function lastBatch(Db $db): int
    {
        self::applied($db);
        return (int)($db->sql('SELECT MAX(batch) AS b FROM migrations')[0]['b'] ?? 0);
    }

    /**
     * one migration's up() or down() in a transaction (with its row in the migrations table). SQLite: foreign key checks
     * are off meanwhile (a table rebuild needs it) and PRAGMA foreign_key_check runs before the commit.
     */
    private static function runOne(Db $db, string $name, string $dir, int $batch = 0): void
    {
        $prev = Schema::$db;
        Schema::$db = $db; // Schema::create() ... inside up() / down() runs on this connection
        $fkOff = $db->driver === 'sqlite' && $db->txDepth === 0;
        if ($fkOff) {
            $db->exec('PRAGMA foreign_keys = OFF');
        }
        try {
            Db::transaction(function (Db $db) use ($name, $dir, $batch, $fkOff) {
                if ($dir === 'up') {
                    (self::$migrations[$name])()->up($db);
                    $db->sql('INSERT INTO migrations (name, batch) VALUES (?, ?)', [$name, $batch]);
                } else {
                    if (isset(self::$migrations[$name])) {
                        (self::$migrations[$name])()->down($db);
                    }
                    $db->sql('DELETE FROM migrations WHERE name = ?', [$name]);
                }
                if ($fkOff) {
                    $bad = $db->pdo->query('PRAGMA foreign_key_check')->fetchAll(\PDO::FETCH_ASSOC);
                    if ($bad) {
                        throw new \RuntimeException("rows of {$bad[0]['table']} reference missing rows of {$bad[0]['parent']}");
                    }
                }
            }, $db);
        } catch (\Throwable $e) {
            throw new \RuntimeException('migration ' . $name . ($dir === 'down' ? ' (down)' : '') . ' failed: ' . $e->getMessage(), 0, $e);
        } finally {
            Schema::$db = $prev;
            if ($fkOff) {
                $db->exec('PRAGMA foreign_keys = ON');
            }
        }
    }

    /** drops every table and runs all the migrations again (phpn migrate:fresh); returns the names that ran */
    public static function fresh(Db $db): array
    {
        $prev = Schema::$db;
        Schema::$db = $db;
        try {
            Schema::dropAllTables();
        } finally {
            Schema::$db = $prev;
        }
        return self::migrate($db);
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
        $db->exec('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(255) PRIMARY KEY, batch INTEGER NOT NULL, ran BIGINT NOT NULL DEFAULT '
            . Db::nowSql($db->driver) . ')');
        $out = [];
        foreach ($db->sql('SELECT name, batch FROM migrations') as $r) {
            $out[$r['name']] = (int)$r['batch'];
        }
        return $out;
    }
}
