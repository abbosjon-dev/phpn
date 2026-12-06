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
// Queries return a Phpn\Collection (lib/Collection.php): Task::all()->pluck('title'), ->groupBy('done'), ->sum('hours') ...
//
// Eager loading (one query per relation instead of one per row) and pagination:
//   Project::with('tasks')->get();   $project->tasks;   $project->load('tasks');   Task::with('project.brief')->get();
//   Project::with(['tasks' => fn (ModelQuery $q) => $q->where('done', false)])->withCount('tasks')->get();
//   $projects->loadMissing('tasks.project');   Project::withSum('tasks', 'hours')->get();   // ->tasks_sum_hours
//   Task::latest()->paginate(page: 2, perPage: 20);   // Paginator: {data, page, perPage, total, lastPage}
//   Task::latest()->paginate(perPage: 20);            // page: the request's ?page=, with links; simplePaginate(): no COUNT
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
//   use SoftDeletes;                                                     // the same as a trait (adds $deleted_at)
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

/**
 * soft deletes as a trait (the same as const SOFT_DELETES = true plus the deleted_at property):
 *   class Post extends Model { use SoftDeletes; ... }
 * delete() sets deleted_at; queries skip trashed rows; withTrashed(), onlyTrashed(), restore(), forceDelete(), trashed()
 */
trait SoftDeletes
{
    public ?int $deleted_at = null;

    public static function usesSoftDeletes(): bool
    {
        return true;
    }
}

/**
 * a global scope as a class: Post::addGlobalScope(new PublishedScope()) or const GLOBAL_SCOPES = [PublishedScope::class];
 * left out with ->withoutGlobalScope(PublishedScope::class)
 */
interface Scope
{
    public function apply(ModelQuery $query, Model $model): void;
}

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
    /** columns (and relations) left out of toArray() / JSON responses: const HIDDEN = ['password'] */
    const HIDDEN = [];
    /** when not empty: only these columns / relations / appended accessors are in toArray() / JSON */
    const VISIBLE = [];
    /** global scope classes (implementing Phpn\Scope) added when the model is first used: const GLOBAL_SCOPES = [ActiveScope::class] */
    const GLOBAL_SCOPES = [];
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

    /** @var array{hidden?: list<string>, visible?: list<string>, appends?: list<string>} makeHidden() / makeVisible() / append() of this instance */
    protected array $serialization = [];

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
        foreach (static::GLOBAL_SCOPES as $scope) {
            static::addGlobalScope(new $scope());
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

    /**
     * a condition added to every query of this model:
     *   addGlobalScope('active', fn (ModelQuery $q) => $q->where('active', true));
     *   addGlobalScope(new ActiveScope());    // a class implementing Phpn\Scope; its name is the class name
     */
    public static function addGlobalScope(string|Scope $name, ?\Closure $fn = null): void
    {
        if ($name instanceof Scope) {
            $scope = $name;
            $cls = static::class;
            self::$scopes[$cls][get_class($scope)] = function (ModelQuery $q) use ($scope, $cls) {
                $scope->apply($q, new $cls());
            };
            return;
        }
        if ($fn === null) {
            throw new \InvalidArgumentException("addGlobalScope('$name'): give the closure (or pass a Phpn\\Scope object)");
        }
        self::$scopes[static::class][$name] = $fn;
    }

    /** a global scope of this model is registered (by name or Scope class) */
    public static function hasGlobalScope(string $name): bool
    {
        return isset(static::globalScopes()[$name]);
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

    /** soft deletes: a query without trashed rows (the default; undoes withTrashed()) */
    public static function withoutTrashed(): ModelQuery
    {
        return static::query()->withoutTrashed();
    }

    /** const SOFT_DELETES = true, or `use SoftDeletes;` */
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

    /** every row: a Collection of models */
    public static function all(): Collection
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

    /**
     * eager loading: Project::with('tasks', 'brief')->get() — one query per relation; 'tasks.project' nests;
     * constraints: Project::with(['tasks' => fn (ModelQuery $q) => $q->where('done', false)])
     */
    public static function with(string|array ...$relations): ModelQuery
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
    public static function paginate(int $page = 0, int $perPage = 20): Paginator
    {
        return static::query()->paginate($page, $perPage);
    }

    /** Task::simplePaginate(page: 2, perPage: 20) — see ModelQuery::simplePaginate() */
    public static function simplePaginate(int $page = 0, int $perPage = 20): SimplePaginator
    {
        return static::query()->simplePaginate($page, $perPage);
    }

    /** Task::cursorPaginate(20, $cursor) — see ModelQuery::cursorPaginate() */
    public static function cursorPaginate(int $perPage = 20, ?string $cursor = null): CursorPaginator
    {
        return static::query()->cursorPaginate($perPage, $cursor);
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
            if (!is_string($k) || $k === 'relations' || $k === 'validationErrors' || $k === 'serialization' || !property_exists($this, $k)) {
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

    /** a new instance read from the database (null if the row is gone); $with: relations to load */
    public function fresh(string|array ...$with): ?static
    {
        if ($this->id === 0) {
            return null;
        }
        $m = static::query()->withTrashed()->withoutGlobalScopes()->where(static::table() . '.id', $this->id)->first();
        if ($m !== null && $with) {
            self::loadRelations([$m], ...$with);
        }
        return $m;
    }

    /** sets updated_at to now and saves only that column (false without timestamps or for an unsaved model) */
    public function touch(): bool
    {
        $col = static::UPDATED_AT;
        if ($this->id === 0 || !static::usesTimestamp($col)) {
            return false;
        }
        $this->$col = static::freshTimestamp();
        return db()->from(static::table())->update($this->id, [$col => $this->$col]) > 0;
    }

    /** the same row: same class and id */
    public function is(?Model $other): bool
    {
        return $other !== null && get_class($other) === static::class && $other->id === $this->id && $this->id !== 0;
    }

    public function isNot(?Model $other): bool
    {
        return !$this->is($other);
    }

    /** leaves columns / relations out of this model's toArray() / JSON (on top of HIDDEN) */
    public function makeHidden(string ...$cols): static
    {
        $this->serialization['hidden'] = array_values(array_unique(array_merge($this->serialization['hidden'] ?? [], $cols)));
        $this->serialization['visible'] = array_values(array_diff($this->serialization['visible'] ?? [], $cols));
        return $this;
    }

    /** shows HIDDEN columns in this model's toArray() / JSON */
    public function makeVisible(string ...$cols): static
    {
        $this->serialization['visible'] = array_values(array_unique(array_merge($this->serialization['visible'] ?? [], $cols)));
        $this->serialization['hidden'] = array_values(array_diff($this->serialization['hidden'] ?? [], $cols));
        return $this;
    }

    /** adds accessors to this model's toArray() / JSON (on top of APPENDS): $user->append('full_name') */
    public function append(string ...$attrs): static
    {
        $this->serialization['appends'] = array_values(array_unique(array_merge($this->serialization['appends'] ?? [], $attrs)));
        return $this;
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

    /** the relation $name: a Collection for hasMany, ?Model for hasOne / belongsTo (loaded once, then cached) */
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

    /**
     * lazy eager loading: $project->load('tasks', 'brief') — (re)loads the relations; 'tasks.project' nests;
     * constraints: $project->load(['tasks' => fn (ModelQuery $q) => $q->where('done', false)])
     */
    public function load(string|array ...$relations): static
    {
        self::loadRelations([$this], ...$relations);
        return $this;
    }

    /** load() only the relations that are not loaded yet ('tasks.project': also the tasks' projects that are missing) */
    public function loadMissing(string|array ...$relations): static
    {
        self::loadMissingRelations([$this], ...$relations);
        return $this;
    }

    /** adds <relation>_count (withCount() for a model you already have): $post->loadCount('comments')->comments_count */
    public function loadCount(string|array ...$relations): static
    {
        self::loadCounts([$this], ...$relations);
        return $this;
    }

    /**
     * with() / load() arguments -> path => ?constraint: 'a', 'a.b', ['a' => fn ($q) => ..., 'b'], or a list of such arrays
     * @return array<string, ?\Closure>
     */
    public static function normalizeRelations(array $relations): array
    {
        $out = [];
        foreach ($relations as $r) {
            if (is_string($r)) {
                $out[$r] = $out[$r] ?? null;
                continue;
            }
            foreach ((array)$r as $k => $v) {
                if (is_int($k)) {
                    $out[(string)$v] = $out[(string)$v] ?? null;
                } else {
                    $out[$k] = $v instanceof \Closure ? $v : null;
                }
            }
        }
        return $out;
    }

    /** path => constraint -> first segment => [constraint, [nested path => constraint]] */
    private static function relationTree(array $relations): array
    {
        $tree = [];
        foreach (self::normalizeRelations($relations) as $path => $fn) {
            $parts = explode('.', (string)$path, 2);
            if (!isset($tree[$parts[0]])) {
                $tree[$parts[0]] = [null, []];
            }
            if (count($parts) === 1) {
                $tree[$parts[0]][0] = $fn;
            } else {
                $tree[$parts[0]][1][$parts[1]] = $fn;
            }
        }
        return $tree;
    }

    /** models grouped by class (the owners of a morphTo relation can be of several classes) */
    private static function byClass(array $models): array
    {
        $groups = [];
        foreach ($models as $m) {
            $groups[get_class($m)][] = $m;
        }
        return $groups;
    }

    /**
     * loads relations for a list of models with one query per relation (WHERE key IN (...)):
     *   Model::loadRelations($projects, 'tasks', 'brief');   // 'tasks.project' — nested, relative to the tasks
     *   Model::loadRelations($projects, ['tasks' => fn (ModelQuery $q) => $q->latest()]);
     * @param list<Model>|Collection $models
     */
    public static function loadRelations(array|Collection $models, string|array ...$relations): array|Collection
    {
        $list = $models instanceof Collection ? array_values($models->all()) : $models;
        if (!$list) {
            return $models;
        }
        $tree = self::relationTree($relations);
        foreach (self::byClass($list) as $group) {
            foreach ($tree as $name => $node) {
                $loaded = self::eagerLoad($group, (string)$name, $node[0]);
                if ($node[1] && $loaded) {
                    self::loadRelations($loaded, $node[1]);
                }
            }
        }
        return $models;
    }

    /** loadRelations() for the relations (at every level of a nested path) the models do not have loaded yet */
    public static function loadMissingRelations(array|Collection $models, string|array ...$relations): array|Collection
    {
        $list = $models instanceof Collection ? array_values($models->all()) : $models;
        if (!$list) {
            return $models;
        }
        $tree = self::relationTree($relations);
        foreach (self::byClass($list) as $group) {
            foreach ($tree as $name => $node) {
                $name = (string)$name;
                $missing = [];
                foreach ($group as $m) {
                    if (!array_key_exists($name, $m->relations)) {
                        $missing[] = $m;
                    }
                }
                if ($missing) {
                    self::eagerLoad($missing, $name, $node[0]);
                }
                if (!$node[1]) {
                    continue;
                }
                $related = [];
                foreach ($group as $m) {
                    $v = $m->relations[$name];
                    if ($v instanceof Collection) {
                        foreach ($v->all() as $x) {
                            $related[] = $x;
                        }
                    } elseif ($v instanceof Model) {
                        $related[] = $v;
                    }
                }
                if ($related) {
                    self::loadMissingRelations($related, $node[1]);
                }
            }
        }
        return $models;
    }

    /** withCount() for models already loaded: one query per class adds <relation>_count to all of them */
    public static function loadCounts(array|Collection $models, string|array ...$relations): array|Collection
    {
        $list = $models instanceof Collection ? array_values($models->all()) : $models;
        foreach (self::byClass($list) as $cls => $group) {
            $ids = self::keysOf($group, 'id');
            if (!$ids) {
                continue;
            }
            $q = $cls::query()->withTrashed()->withoutGlobalScopes()->withCount(...$relations);
            $by = [];
            foreach ($q->whereIn($cls::table() . '.id', $ids)->get()->all() as $row) {
                $by[$row->id] = $row;
            }
            foreach ($group as $m) {
                foreach ($q->aggregateAliases() as $alias) {
                    $m->relations[$alias] = isset($by[$m->id]) ? ($by[$m->id]->relations[$alias] ?? 0) : 0;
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

    /** loads one relation into every model ($fn: a with() constraint on the relation's query); returns the related models found */
    private static function eagerLoad(array $models, string $name, ?\Closure $fn = null): array
    {
        $first = $models[0];
        $d = self::describe($first, $name);
        if ($d === null) {
            throw new \RuntimeException(method_exists($first, $name)
                ? get_class($first) . '::' . $name . '() is not a relation (hasMany / hasOne / belongsTo)'
                : 'undefined relation ' . get_class($first) . '::' . $name . '()');
        }
        [$kind, $related, $fk, $key, $extra, $q] = $d;
        if ($kind === 'morphTo') {
            return self::eagerLoadMorphTo($models, $name, $extra['type'], $fk, $key, $fn);
        }
        $q = $q ?? new ModelQuery($related, db()->from($related::table()));
        if ($fn !== null) {
            $q = $q->apply($fn);
        }
        if ($kind === 'pivot') {
            return self::eagerLoadPivot($models, $name, $fk, $key, $q);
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
                $found = $q->whereIn($their, $keys)->get()->all();
            }
            foreach ($found as $r) {
                $by[(string)$r->$their][] = $r;
            }
        }
        $single = $kind === 'one' || $kind === 'belongs' || ($kind === 'through' && $extra['one']);
        foreach ($models as $m) {
            $list = $by[(string)$m->$own] ?? [];
            $m->relations[$name] = $single ? ($list[0] ?? null) : new Collection($list);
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

    /** morphTo: one query per owner type (WHERE key IN (...)); a constraint applies to every type's query */
    private static function eagerLoadMorphTo(array $models, string $name, string $typeCol, string $idCol, string $ownerKey, ?\Closure $fn = null): array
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
            if (!$keys) {
                continue;
            }
            $q = $cls::query();
            if ($fn !== null) {
                $q = $q->apply($fn);
            }
            foreach ($q->whereIn($ownerKey, $keys)->get()->all() as $o) {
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
        $found = $keys ? $q->whereIn($q->pivotRelation()->table . '.' . $fk, $keys)->get()->all() : [];
        $by = [];
        foreach ($found as $r) {
            $pivot = $r->relations['pivot'];
            $by[(string)$pivot->attributes[$fk]][] = $r;
        }
        foreach ($models as $m) {
            $m->relations[$name] = new Collection($by[(string)$m->$key] ?? []);
        }
        return $found;
    }

    /** the columns: public properties without loaded relations (what save() writes) */
    public function attributes(): array
    {
        $a = get_object_vars($this);
        unset($a['relations'], $a['validationErrors'], $a['serialization']);
        return $a;
    }

    /** columns plus loaded relations (also what json_encode / API responses use) */
    public function toArray(): array
    {
        $a = $this->attributes();
        foreach (array_merge(static::APPENDS, $this->serialization['appends'] ?? []) as $name) {
            $a[$name] = $this->__get($name);
        }
        foreach ($this->relations as $name => $v) {
            if ($v instanceof Model || $v instanceof Pivot || $v instanceof Collection) {
                $a[$name] = $v->toArray();
            } elseif (is_array($v)) {
                $a[$name] = array_map(fn ($m) => $m instanceof Model ? $m->toArray() : $m, $v);
            } else {
                $a[$name] = $v;
            }
        }
        $visible = array_merge(static::VISIBLE, static::VISIBLE ? ($this->serialization['visible'] ?? []) : []);
        if ($visible) {
            $a = array_intersect_key($a, array_flip($visible));
        }
        foreach (array_merge(static::HIDDEN, $this->serialization['hidden'] ?? []) as $h) {
            if (!in_array($h, $this->serialization['visible'] ?? [], true)) {
                unset($a[$h]);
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
     * @param array<string, ?\Closure> $eager relations get() loads (with()): path => constraint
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
    /** @var array<string, string> withCount() / withSum() ... columns: alias -> cast (int, float, bool, mixed) */
    private array $aggregates = [];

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
            $this->aggregates = $out->aggregates;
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

    /**
     * eager loading: ->with('tasks', 'brief') — each relation is loaded with one extra query by get() / first() / paginate();
     * 'tasks.project' nests; constraints: ->with(['tasks' => fn (ModelQuery $q) => $q->where('done', false)->latest()])
     */
    public function with(string|array ...$relations): ModelQuery
    {
        $c = $this->inPlace ? $this : clone $this;
        foreach (Model::normalizeRelations($relations) as $path => $fn) {
            $c->eager[$path] = $fn ?? ($c->eager[$path] ?? null);
        }
        return $c;
    }

    /** leaves out relations with() added (e.g. ones a relation method or a scope adds) */
    public function without(string ...$relations): ModelQuery
    {
        $c = $this->inPlace ? $this : clone $this;
        foreach ($relations as $r) {
            unset($c->eager[$r]);
        }
        return $c;
    }

    /** the relations get() eager loads: path => ?constraint */
    public function getEagerLoads(): array
    {
        return $this->eager;
    }

    /** the columns withCount() / withSum() ... add (aliases) */
    public function aggregateAliases(): array
    {
        return array_keys($this->aggregates);
    }

    /** soft deletes: include trashed rows */
    public function withTrashed(): ModelQuery
    {
        $c = $this->inPlace ? $this : clone $this;
        $c->trashed = 'with';
        return $c;
    }

    /** soft deletes: no trashed rows (the default; undoes withTrashed()) */
    public function withoutTrashed(): ModelQuery
    {
        $c = $this->inPlace ? $this : clone $this;
        $c->trashed = 'without';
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
            $m = $cls::hydrate($row);
            return $this->aggregates ? $this->withAggregates($m, $row) : $m;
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
        return $this->aggregates ? $this->withAggregates($m, $cols) : $m;
    }

    /** withCount() / withSum() ... values of a fetched row -> $model->posts_count (kept with the relations, never saved) */
    private function withAggregates(Model $m, array $row): Model
    {
        foreach ($this->aggregates as $alias => $cast) {
            if (!array_key_exists($alias, $row) || property_exists($m, $alias)) {
                continue;
            }
            $v = $row[$alias];
            $m->setRelation($alias, match ($cast) {
                'int' => (int)$v,
                'bool' => (bool)(int)$v,
                'float' => $v === null ? null : (float)$v,
                default => is_string($v) && is_numeric($v) ? $v + 0 : $v,
            });
        }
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
     * the related query of $relation correlated with this query's rows (EXISTS / COUNT subqueries), $fn applied after
     * the correlation; every relation kind except morphTo
     * @return array{0: ModelQuery, 1: string} the query and the related table
     */
    private function relatedSubquery(string $relation, ?\Closure $fn, string $op): array
    {
        $cls = $this->model;
        $info = $cls::relationInfo($relation);
        if ($info === null) {
            throw new \LogicException("$op('$relation'): " . (method_exists($cls, $relation) ? "$cls::$relation() is not a relation" : "undefined relation $cls::$relation()"));
        }
        if ($info['kind'] === 'morphTo') {
            throw new \LogicException("$op('$relation'): not supported for morphTo relations");
        }
        $related = $info['related'];
        $rt = $related::table();
        $own = $this->q->getTable();
        $sub = $info['query'] ?? $related::query(); // the relation method's query: its conditions (morph type, where ...) apply
        $sub = match ($info['kind']) {
            'belongs' => $sub->whereColumn("$rt.{$info['key']}", '=', "$own.{$info['foreignKey']}"),
            'pivot' => $sub->whereColumn($sub->pivotRelation()->table . '.' . $info['foreignKey'], '=', "$own.{$info['key']}"),
            'through' => $sub->whereColumn($info['foreignKey'], '=', "$own.{$info['key']}"),
            default => $sub->whereColumn("$rt.{$info['foreignKey']}", '=', "$own.{$info['key']}"),
        };
        $sub = $sub->relationBase(); // an orWhere() in $fn stays inside the relation's conditions
        if ($fn !== null) {
            $sub = $sub->apply($fn);
        }
        // the relation's ordering (hasMany(...)->latest()) means nothing in an EXISTS / COUNT subquery — and PostgreSQL
        // rejects ORDER BY next to an aggregate
        return [$sub->reorder(), $rt];
    }

    /**
     * rows with (or without) related rows: has('posts'), has('posts', '>=', 3), whereHas('posts', fn ($q) => $q->where('published', true)),
     * doesntHave('posts'), whereDoesntHave(...), has('posts.comments') (nested) — every relation kind except morphTo
     * (an EXISTS subquery; a count other than ">= 1" compares a COUNT subquery)
     */
    public function whereHas(string $relation, ?\Closure $fn = null, string $op = '>=', int $count = 1): ModelQuery
    {
        return $this->hasWhere('AND', $relation, $fn, $op, $count);
    }

    public function orWhereHas(string $relation, ?\Closure $fn = null, string $op = '>=', int $count = 1): ModelQuery
    {
        return $this->hasWhere('OR', $relation, $fn, $op, $count);
    }

    private function hasWhere(string $boolean, string $relation, ?\Closure $fn, string $op, int $count): ModelQuery
    {
        $not = ($op === '<' && $count === 1) || ($op === '=' && $count === 0);
        if (str_contains($relation, '.')) {
            // posts.comments: rows with posts that have comments (doesntHave: rows with no post that has comments)
            [$first, $rest] = explode('.', $relation, 2);
            [$iop, $icount] = $not ? ['>=', 1] : [$op, $count];
            return $this->hasWhere($boolean, $first, fn (ModelQuery $q) => $q->whereHas($rest, $fn, $iop, $icount), $not ? '<' : '>=', 1);
        }
        [$sub] = $this->relatedSubquery($relation, $fn, 'whereHas');
        $base = $sub->toBase();
        if ($op === '>=' && $count === 1) {
            return $this->wrap($this->q->whereExists($base, $boolean));
        }
        if ($not) {
            return $this->wrap($this->q->whereExists($base, $boolean, true));
        }
        if (!in_array($op, ['=', '<>', '!=', '<', '<=', '>', '>='], true)) {
            throw new \InvalidArgumentException("whereHas('$relation'): unknown operator $op");
        }
        $sub = $base->select(Db::raw('COUNT(*)'));
        $sql = '(' . $sub->toSql() . ") $op ?";
        $b = [...$sub->getBindings(), $count];
        return $this->wrap($boolean === 'OR' ? $this->q->orWhereRaw($sql, $b) : $this->q->whereRaw($sql, $b));
    }

    public function has(string $relation, string $op = '>=', int $count = 1): ModelQuery
    {
        return $this->whereHas($relation, null, $op, $count);
    }

    public function orHas(string $relation, string $op = '>=', int $count = 1): ModelQuery
    {
        return $this->orWhereHas($relation, null, $op, $count);
    }

    public function doesntHave(string $relation): ModelQuery
    {
        return $this->whereHas($relation, null, '<', 1);
    }

    public function orDoesntHave(string $relation): ModelQuery
    {
        return $this->orWhereHas($relation, null, '<', 1);
    }

    public function whereDoesntHave(string $relation, ?\Closure $fn = null): ModelQuery
    {
        return $this->whereHas($relation, $fn, '<', 1);
    }

    public function orWhereDoesntHave(string $relation, ?\Closure $fn = null): ModelQuery
    {
        return $this->orWhereHas($relation, $fn, '<', 1);
    }

    /** whereHas() with one condition: whereRelation('comments', 'approved', true), whereRelation('posts', 'views', '>', 100) */
    public function whereRelation(string $relation, string $col, mixed $op = null, mixed $val = "\0phpn:none"): ModelQuery
    {
        return $this->whereHas($relation, fn (ModelQuery $q) => $q->where($col, $op, $val));
    }

    public function orWhereRelation(string $relation, string $col, mixed $op = null, mixed $val = "\0phpn:none"): ModelQuery
    {
        return $this->orWhereHas($relation, fn (ModelQuery $q) => $q->where($col, $op, $val));
    }

    /** whereHas() + with() with the same constraint: only rows that have matching related rows, and only those are loaded */
    public function withWhereHas(string $relation, ?\Closure $fn = null): ModelQuery
    {
        return $this->whereHas($relation, $fn)->with([$relation => $fn]);
    }

    /**
     * adds "<relation>_count" (a subquery) to every model: withCount('posts') — read it as $user->posts_count
     * (kept with the relations, in toArray() / JSON, never saved); withCount(['posts' => fn ($q) => $q->where(...)]),
     * withCount('posts as drafts_count'); every relation kind except morphTo
     */
    public function withCount(string|array ...$relations): ModelQuery
    {
        return $this->withAggregate($relations, 'count');
    }

    /** "<relation>_sum_<column>": withSum('orders', 'total') -> $user->orders_sum_total (null when there are none) */
    public function withSum(string|array $relation, string $column): ModelQuery
    {
        return $this->withAggregate([$relation], 'sum', $column);
    }

    public function withAvg(string|array $relation, string $column): ModelQuery
    {
        return $this->withAggregate([$relation], 'avg', $column);
    }

    public function withMin(string|array $relation, string $column): ModelQuery
    {
        return $this->withAggregate([$relation], 'min', $column);
    }

    public function withMax(string|array $relation, string $column): ModelQuery
    {
        return $this->withAggregate([$relation], 'max', $column);
    }

    /** "<relation>_exists" (bool): withExists('comments') */
    public function withExists(string|array ...$relations): ModelQuery
    {
        return $this->withAggregate($relations, 'exists');
    }

    /** a related aggregate per row as a subquery column: $fn count | sum | avg | min | max | exists */
    public function withAggregate(array $relations, string $fn, string $column = '*'): ModelQuery
    {
        $fn = strtolower($fn);
        if (!in_array($fn, ['count', 'sum', 'avg', 'min', 'max', 'exists'], true)) {
            throw new \InvalidArgumentException("withAggregate(): unknown function $fn");
        }
        $q = $this->q->hasColumns() ? $this->q : $this->q->select($this->q->getTable() . '.*');
        $aggs = $this->aggregates;
        foreach (Model::normalizeRelations($relations) as $spec => $constraint) {
            $name = (string)$spec;
            $alias = '';
            if (preg_match('/^(\S+)\s+as\s+(\w+)$/i', $name, $mm)) {
                [$name, $alias] = [$mm[1], $mm[2]];
            }
            if ($alias === '') {
                $snake = strtolower((string)preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $name));
                $alias = match ($fn) {
                    'count' => "{$snake}_count",
                    'exists' => "{$snake}_exists",
                    default => "{$snake}_{$fn}_" . str_replace(['.', '->'], '_', $column),
                };
            }
            [$sub, $rt] = $this->relatedSubquery($name, $constraint, 'with' . ucfirst($fn));
            $base = $sub->toBase();
            if ($fn === 'exists') {
                $inner = $base->select(Db::raw('1'));
                $q = $q->selectRaw('CASE WHEN EXISTS (' . $inner->toSql() . ') THEN 1 ELSE 0 END AS ' . Query::wrapName($alias), $inner->getBindings());
            } else {
                $col = $column === '*' ? '*' : $base->col(str_contains($column, '.') ? $column : "$rt.$column");
                $q = $q->selectSub($base->select(Db::raw(strtoupper($fn) . "($col)")), $alias);
            }
            $aggs[$alias] = match ($fn) {
                'count' => 'int',
                'exists' => 'bool',
                'avg' => 'float',
                default => 'mixed',
            };
        }
        $c = $this->wrap($q);
        $c->aggregates = $aggs;
        return $c;
    }

    /** the models: a Collection (->all() for a plain array) */
    public function get(): Collection
    {
        return new Collection($this->getModels());
    }

    /** @return list<Model> the models as a plain array, relations loaded */
    public function getModels(): array
    {
        $out = [];
        foreach ($this->scoped()->all() as $row) {
            $out[] = $this->make($row);
        }
        if ($this->eager && $out) {
            Model::loadRelations($out, $this->eager);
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
            Model::loadRelations($out, $this->eager);
        }
        return [$out, $by];
    }

    /**
     * one page of models plus the total: Task::latest()->paginate(page: 2, perPage: 20)
     * -> Paginator, JSON {"data": [...], "page": 2, "perPage": 20, "total": 45, "lastPage": 3}
     * Two queries (COUNT + the page); page < 0 is page 1; a page after the last one has empty data.
     * page 0 (the default): the current request's ?page= (1 outside a request), and the JSON gets links (withLinks()).
     */
    public function paginate(int $page = 0, int $perPage = 20): Paginator
    {
        [$page, $auto] = Paginator::resolvePage($page);
        $perPage = max(1, $perPage);
        $total = $this->scoped()->count();
        $data = $total > ($page - 1) * $perPage ? $this->page($page, $perPage)->getModels() : [];
        $p = new Paginator($data, $page, $perPage, $total);
        return $auto ? $p->withLinks() : $p;
    }

    /**
     * a page without the total (no COUNT query — one query for perPage + 1 rows): "previous / next" pagers, infinite lists
     * -> SimplePaginator, JSON {"data": [...], "page": 2, "perPage": 20, "hasMore": true}; page 0: as paginate()
     */
    public function simplePaginate(int $page = 0, int $perPage = 20): SimplePaginator
    {
        [$page, $auto] = Paginator::resolvePage($page);
        $perPage = max(1, $perPage);
        $items = $this->limit($perPage + 1, ($page - 1) * $perPage)->getModels();
        $more = count($items) > $perPage;
        if ($more) {
            array_pop($items);
        }
        $p = new SimplePaginator($items, $page, $perPage, $more);
        return $auto ? $p->withLinks() : $p;
    }

    /** the same as get() */
    public function all(): Collection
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
            Model::loadRelations([$m], $this->eager);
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
            $models = $q->page($page, $size)->getModels();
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
            $models = $q->limit($size)->getModels();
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
            $models = $q->page($page, $size)->getModels();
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
            $models = $q->limit($size)->getModels();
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
        return CursorPaginator::run($this, max(1, $perPage), $cursor, fn (ModelQuery $q) => $q->getModels());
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
 * what the paginators share: the page's items ($p->data — models or rows), foreach / count(), links, through()
 */
abstract class BasePaginator implements \JsonSerializable, \IteratorAggregate, \Countable
{
    /** withLinks() / withPath(): the URL path the page links point at ('' — no links in the JSON) */
    public string $path = '';
    /** query parameters kept in the links (besides the page / cursor) */
    public array $query = [];

    /** @param list<mixed> $data models (ModelQuery) or rows (Query) of this page */
    public function __construct(public array $data)
    {
    }

    /** the page number for paginate(0): the current request's ?page= ([page, true]) — 1 outside a request; a given page: [max(1, page), false] */
    public static function resolvePage(int $page, string $name = 'page'): array
    {
        if ($page !== 0) {
            return [max(1, $page), false];
        }
        $r = RequestContext::$request;
        if ($r === null) {
            return [1, false];
        }
        $v = $r->query[$name] ?? '1';
        return [is_numeric($v) ? max(1, (int)$v) : 1, true];
    }

    /** items on this page */
    public function count(): int
    {
        return count($this->data);
    }

    public function getIterator(): \Iterator
    {
        foreach ($this->data as $k => $v) {
            yield $k => $v;
        }
    }

    /** the items of this page (a plain array) */
    public function items(): array
    {
        return $this->data;
    }

    /** the items of this page as a Collection */
    public function getCollection(): Collection
    {
        return new Collection($this->data);
    }

    public function isEmpty(): bool
    {
        return !$this->data;
    }

    public function isNotEmpty(): bool
    {
        return (bool)$this->data;
    }

    /** replaces every item with $fn($item) (e.g. an API resource or a summary array); returns the paginator */
    public function through(\Closure $fn): static
    {
        $out = [];
        foreach ($this->data as $k => $v) {
            $out[$k] = $fn($v, $k);
        }
        $this->data = $out;
        return $this;
    }

    /** adds links to the JSON: ->withPath('/api/tasks', ['q' => 'x']) (the page / cursor parameter is replaced) */
    public function withPath(string $path, array $query = []): static
    {
        $this->path = $path;
        unset($query[$this->pageParam()]);
        $this->query = $query;
        return $this;
    }

    /** withPath() with the current request's path and query (on the server) */
    public function withLinks(): static
    {
        $r = RequestContext::$request;
        return $this->withPath($r !== null ? $r->path : '/', $r !== null ? $r->query : []);
    }

    /** adds query parameters to the links: ->appends(['sort' => 'name']) */
    public function appends(array $query): static
    {
        unset($query[$this->pageParam()]);
        $this->query = $query + $this->query;
        return $this;
    }

    /** 'page' or 'cursor' */
    abstract protected function pageParam(): string;

    abstract public function previousPageUrl(): ?string;

    abstract public function nextPageUrl(): ?string;

    abstract public function toArray(): array;

    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }

    /** the items as JSON-ready arrays */
    protected function dataArray(): array
    {
        $out = [];
        foreach ($this->data as $item) {
            $out[] = $item instanceof Model ? $item->toArray() : ($item instanceof \JsonSerializable ? $item->jsonSerialize() : $item);
        }
        return $out;
    }

    /** a link of the HTML pager */
    protected static function linkHtml(?string $url, string $label, string $rel = ''): string
    {
        $label = htmlspecialchars($label, ENT_QUOTES);
        if ($url === null) {
            return '<span class="disabled" aria-disabled="true">' . $label . '</span>';
        }
        return '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '"' . ($rel !== '' ? ' rel="' . $rel . '"' : '') . '>' . $label . '</a>';
    }

    /**
     * an HTML pager for server views: {$posts->links() nofilter} — <nav class="pagination"> with previous / next
     * (and page numbers for paginate()); empty when everything fits on one page
     */
    public function links(string $prev = '‹ Previous', string $next = 'Next ›'): string
    {
        if ($this->previousPageUrl() === null && $this->nextPageUrl() === null) {
            return '';
        }
        return '<nav class="pagination" aria-label="Pagination">' . self::linkHtml($this->previousPageUrl(), $prev, 'prev')
            . ' ' . self::linkHtml($this->nextPageUrl(), $next, 'next') . '</nav>';
    }
}

/**
 * one page of results: Task::latest()->paginate(page: 2, perPage: 20), db()->tasks->paginate(2)
 * JSON (a controller can return it): {"data": [...], "page": 2, "perPage": 20, "total": 45, "lastPage": 3}
 * foreach ($page as $task), count($page), $page->links() (HTML), ->through(fn ($t) => ...) work too.
 */
final class Paginator extends BasePaginator
{
    public int $lastPage;

    /** @param list<mixed> $data models (ModelQuery) or rows (Query) of this page */
    public function __construct(array $data, public int $page, public int $perPage, public int $total)
    {
        parent::__construct($data);
        $this->lastPage = max(1, (int)ceil($total / max(1, $perPage)));
    }

    protected function pageParam(): string
    {
        return 'page';
    }

    public function hasMore(): bool
    {
        return $this->page < $this->lastPage;
    }

    public function hasMorePages(): bool
    {
        return $this->hasMore();
    }

    /** more than one page */
    public function hasPages(): bool
    {
        return $this->lastPage > 1;
    }

    public function onFirstPage(): bool
    {
        return $this->page <= 1;
    }

    public function onLastPage(): bool
    {
        return $this->page >= $this->lastPage;
    }

    /** the URL of page $n (null outside 1..lastPage) */
    public function url(int $n): ?string
    {
        if ($n < 1 || $n > $this->lastPage) {
            return null;
        }
        return ($this->path !== '' ? $this->path : '') . '?' . http_build_query($this->query + ['page' => $n]);
    }

    public function previousPageUrl(): ?string
    {
        return $this->page > 1 ? $this->url(min($this->page - 1, $this->lastPage)) : null;
    }

    public function nextPageUrl(): ?string
    {
        return $this->url($this->page + 1);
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

    /** previous, the page numbers around this one ($onEachSide), first / last and next; "…" for the gaps */
    public function links(string $prev = '‹ Previous', string $next = 'Next ›', int $onEachSide = 2): string
    {
        if ($this->lastPage <= 1) {
            return '';
        }
        $parts = [self::linkHtml($this->previousPageUrl(), $prev, 'prev')];
        $lo = max(1, $this->page - $onEachSide);
        $hi = min($this->lastPage, $this->page + $onEachSide);
        if ($lo > 1) {
            $parts[] = self::linkHtml($this->url(1), '1');
            if ($lo > 2) {
                $parts[] = '<span class="gap">…</span>';
            }
        }
        for ($n = $lo; $n <= $hi; $n++) {
            $parts[] = $n === $this->page ? '<span aria-current="page">' . $n . '</span>' : self::linkHtml($this->url($n), (string)$n);
        }
        if ($hi < $this->lastPage) {
            if ($hi < $this->lastPage - 1) {
                $parts[] = '<span class="gap">…</span>';
            }
            $parts[] = self::linkHtml($this->url($this->lastPage), (string)$this->lastPage);
        }
        $parts[] = self::linkHtml($this->nextPageUrl(), $next, 'next');
        return '<nav class="pagination" aria-label="Pagination">' . implode(' ', $parts) . '</nav>';
    }

    public function toArray(): array
    {
        $out = ['data' => $this->dataArray(), 'page' => $this->page, 'perPage' => $this->perPage, 'total' => $this->total, 'lastPage' => $this->lastPage];
        if ($this->path !== '') {
            $out['from'] = $this->from();
            $out['to'] = $this->to();
            $out['links'] = ['first' => $this->url(1), 'last' => $this->url($this->lastPage), 'prev' => $this->url($this->page - 1), 'next' => $this->url($this->page + 1)];
        }
        return $out;
    }
}

/**
 * a page without the total: Post::latest()->simplePaginate(page: 2, perPage: 20) — one query (perPage + 1 rows), no COUNT
 * JSON: {"data": [...], "page": 2, "perPage": 20, "hasMore": true} (+ from, to, links prev / next with withLinks())
 */
final class SimplePaginator extends BasePaginator
{
    /** @param list<mixed> $data models or rows of this page */
    public function __construct(array $data, public int $page, public int $perPage, public bool $more)
    {
        parent::__construct($data);
    }

    protected function pageParam(): string
    {
        return 'page';
    }

    public function hasMore(): bool
    {
        return $this->more;
    }

    public function hasMorePages(): bool
    {
        return $this->more;
    }

    public function onFirstPage(): bool
    {
        return $this->page <= 1;
    }

    /** the URL of page $n (null for n < 1) */
    public function url(int $n): ?string
    {
        return $n < 1 ? null : $this->path . '?' . http_build_query($this->query + ['page' => $n]);
    }

    public function previousPageUrl(): ?string
    {
        return $this->page > 1 ? $this->url($this->page - 1) : null;
    }

    public function nextPageUrl(): ?string
    {
        return $this->more ? $this->url($this->page + 1) : null;
    }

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
        $out = ['data' => $this->dataArray(), 'page' => $this->page, 'perPage' => $this->perPage, 'hasMore' => $this->more];
        if ($this->path !== '') {
            $out['from'] = $this->from();
            $out['to'] = $this->to();
            $out['links'] = ['prev' => $this->previousPageUrl(), 'next' => $this->nextPageUrl()];
        }
        return $out;
    }
}

/**
 * keyset ("cursor") pagination: Post::latest()->cursorPaginate(20, $r->query('cursor'))
 * JSON: {"data": [...], "perPage": 20, "nextCursor": "eyJ2Ijp...", "prevCursor": null, "hasMore": true}
 * No COUNT and no OFFSET: fast on big tables and stable while rows are added. The order comes from the query's
 * orderBy() columns (default: id); the last column should be unique (add ->orderBy('id') after a non-unique one).
 */
final class CursorPaginator extends BasePaginator
{
    public function __construct(array $data, public int $perPage, public ?string $nextCursor, public ?string $prevCursor)
    {
        parent::__construct($data);
    }

    protected function pageParam(): string
    {
        return 'cursor';
    }

    public function previousPageUrl(): ?string
    {
        return $this->link($this->prevCursor);
    }

    public function nextPageUrl(): ?string
    {
        return $this->link($this->nextCursor);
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

    public function hasMorePages(): bool
    {
        return $this->nextCursor !== null;
    }

    private function link(?string $cursor): ?string
    {
        return $cursor === null ? null : $this->path . '?' . http_build_query($this->query + ['cursor' => $cursor]);
    }

    public function toArray(): array
    {
        $out = ['data' => $this->dataArray(), 'perPage' => $this->perPage, 'nextCursor' => $this->nextCursor, 'prevCursor' => $this->prevCursor, 'hasMore' => $this->hasMore()];
        if ($this->path !== '') {
            $out['links'] = ['prev' => $this->link($this->prevCursor), 'next' => $this->link($this->nextCursor)];
        }
        return $out;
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
