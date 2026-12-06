<?php
// phpn model factories, seeders and fake data.
//
//   // database/factories/PostFactory.php
//   namespace Database\Factories;
//   class PostFactory extends Factory
//   {
//       protected string $model = Post::class;            // optional: PostFactory -> App\Models\Post
//       public function definition(): array
//       {
//           return ['title' => fake()->sentence(3), 'user_id' => User::factory(), 'published' => fake()->boolean()];
//       }
//       public function draft(): static { return $this->state(['published' => false]); }   // named state
//   }
//
//   Post::factory()->create();                         // one saved model
//   Post::factory()->count(3)->make(['title' => 'x']); // list of unsaved models
//   Post::factory()->draft()->state(fn (array $a) => ['title' => strtoupper($a['title'])])->create();
//   Post::factory()->count(4)->sequence(['published' => true], ['published' => false])->create();
//   User::factory()->has(Post::factory()->count(3))->create();   // or ->hasPosts(3)
//   Post::factory()->for(User::factory(['name' => 'Ann']))->create();   // or ->forUser(['name' => 'Ann']), ->for($user)
//   Post::factory()->hasAttached(Tag::factory()->count(2), ['note' => 'x'])->create();
//
//   // database/seeders/DatabaseSeeder.php — phpn db:seed, phpn migrate --seed, phpn migrate:fresh --seed
//   namespace Database\Seeders;
//   class DatabaseSeeder extends Seeder
//   {
//       public function run(): void { $this->call(UserSeeder::class);  Post::factory(10)->create(); }
//   }
//   Seeder::seed();  Seeder::seed(UserSeeder::class);   // from code (tests)
//
//   fake()->seed(42);  fake()->name();  fake()->email();  fake()->sentence();  fake()->numberBetween(1, 10);
//   fake()->boolean();  fake()->dateTime();  fake()->uuid();  fake()->randomElement([...]);  fake()->unique()->word();

namespace Phpn;

/** builds models with fake attributes: Post::factory()->count(3)->create() — see the top of this file */
abstract class Factory
{
    /** @var array<string, \Closure(): Factory> factory class -> constructor (the project bootstrap registers database/factories/*.php) */
    public static array $factories = [];

    /** the model class ('' — from the factory name: Database\Factories\PostFactory -> App\Models\Post) */
    protected string $model = '';

    private ?int $count = null;
    /** @var list<array|\Closure|Sequence> states applied in order after definition() */
    private array $states = [];
    /** @var list<array{0: Factory, 1: string}> child factories (has()) */
    private array $has = [];
    /** @var list<array{0: FactoryParent, 1: string}> parents (for()) */
    private array $for = [];
    /** @var list<array{0: mixed, 1: array|\Closure, 2: string}> many-to-many links (hasAttached()) */
    private array $attached = [];
    /** @var list<\Closure> */
    private array $afterMaking = [];
    /** @var list<\Closure> */
    private array $afterCreating = [];

    /** the default attributes of a model */
    abstract public function definition(): array;

    /** a new factory: PostFactory::new() or PostFactory::new(['title' => 'x']) */
    public static function new(array|\Closure $attributes = []): static
    {
        $f = (new static())->configure();
        return $attributes ? $f->state($attributes) : $f;
    }

    /** PostFactory::times(3) — new()->count(3) */
    public static function times(int $count): static
    {
        return static::new()->count($count);
    }

    /** override to add afterMaking() / afterCreating() callbacks to every use of the factory */
    public function configure(): static
    {
        return $this;
    }

    /** the factory of a model class (Model::factory() uses it) */
    public static function factoryForModel(string $model): Factory
    {
        $model = ltrim($model, '\\');
        $rel = str_starts_with($model, 'App\\Models\\') ? substr($model, 11) : substr((string)strrchr('\\' . $model, '\\'), 1);
        $name = 'Database\\Factories\\' . $rel . 'Factory';
        if (isset(self::$factories[$name])) {
            return (self::$factories[$name])()->configure();
        }
        foreach (self::$factories as $make) {
            $f = $make();
            if ($f->modelName() === $model) {
                return $f->configure();
            }
        }
        throw new \RuntimeException("no factory for $model (database/factories/{$rel}Factory.php, phpn make:factory)");
    }

    /** the model class this factory builds */
    public function modelName(): string
    {
        if ($this->model !== '') {
            return ltrim($this->model, '\\');
        }
        $cls = static::class;
        $rel = str_starts_with($cls, 'Database\\Factories\\') ? substr($cls, 19) : substr((string)strrchr('\\' . $cls, '\\'), 1);
        return 'App\\Models\\' . (str_ends_with($rel, 'Factory') ? substr($rel, 0, -7) : $rel);
    }

    /** $this->faker in definition() — the same generator as fake() */
    public function __get(string $name): mixed
    {
        if ($name === 'faker') {
            return Faker::instance();
        }
        throw new \LogicException('undefined property ' . static::class . '::$' . $name);
    }

    // ---- configuration (each call returns a new factory) ----

    /** how many models make() / create() build; with a count they return a list (even for 1) */
    public function count(?int $count): static
    {
        $f = clone $this;
        $f->count = $count;
        return $f;
    }

    /** attributes over definition(): an array, or fn (array $attributes) => [...] */
    public function state(array|\Closure|Sequence $state): static
    {
        $f = clone $this;
        $f->states[] = $state;
        return $f;
    }

    /** a state that cycles through the given ones per model: ->sequence(['role' => 'admin'], ['role' => 'user']) */
    public function sequence(array|\Closure ...$states): static
    {
        return $this->state(new Sequence(...$states));
    }

    /** child models created after each model (hasMany / hasOne / morphMany / belongsToMany): ->has(Comment::factory()->count(3)) */
    public function has(Factory $factory, string $relationship = ''): static
    {
        $f = clone $this;
        $f->has[] = [$factory, $relationship !== '' ? $relationship : self::camel(Model::plural(self::snake($factory->modelName())))];
        return $f;
    }

    /**
     * the parent of a belongsTo / morphTo relation: ->for(User::factory()) (created once, shared by all models) or ->for($user)
     * $relationship defaults to the parent's class name in camelCase (user)
     */
    public function for(Factory|Model $parent, string $relationship = ''): static
    {
        $cls = $parent instanceof Model ? get_class($parent) : $parent->modelName();
        $f = clone $this;
        $f->for[] = [new FactoryParent($parent), $relationship !== '' ? $relationship : self::camel(self::snake($cls))];
        return $f;
    }

    /** many-to-many links: ->hasAttached(Tag::factory()->count(2), ['note' => 'x']) or ->hasAttached($tags, [], 'tags') */
    public function hasAttached(mixed $factory, array|\Closure $pivot = [], string $relationship = ''): static
    {
        if ($relationship === '') {
            $first = is_array($factory) || $factory instanceof Collection ? ($factory[0] ?? null) : $factory;
            $cls = $first instanceof Model ? get_class($first) : ($first instanceof Factory ? $first->modelName() : '');
            $relationship = self::camel(Model::plural(self::snake($cls)));
        }
        $f = clone $this;
        $f->attached[] = [$factory, $pivot, $relationship];
        return $f;
    }

    /** fn (Model $m) => ... after each model is made (also by create()) */
    public function afterMaking(\Closure $callback): static
    {
        $f = clone $this;
        $f->afterMaking[] = $callback;
        return $f;
    }

    /** fn (Model $m) => ... after each model is saved (and its children created) */
    public function afterCreating(\Closure $callback): static
    {
        $f = clone $this;
        $f->afterCreating[] = $callback;
        return $f;
    }

    /** ->hasComments(3), ->hasComments(['body' => 'x']), ->hasComments(2, [...]), ->forUser(['name' => 'Ann']) */
    public function __call(string $method, array $args): mixed
    {
        $cls = $this->modelName();
        if (str_starts_with($method, 'for') && strlen($method) > 3) {
            $rel = lcfirst(substr($method, 3));
            $info = $cls::relationInfo($rel) ?? throw new \BadMethodCallException("$method(): $cls has no relation $rel()");
            $related = $info['related'];
            return $this->for($related::factory()->state($args[0] ?? []), $rel);
        }
        if (str_starts_with($method, 'hasAttached') && strlen($method) > 11) {
            $rel = lcfirst(substr($method, 11));
            $info = $cls::relationInfo($rel) ?? throw new \BadMethodCallException("$method(): $cls has no relation $rel()");
            $related = $info['related'];
            $f = $related::factory();
            if (is_int($args[0] ?? null)) {
                $f = $f->count(array_shift($args));
            }
            return $this->hasAttached($f, $args[0] ?? [], $rel);
        }
        if (str_starts_with($method, 'has') && strlen($method) > 3) {
            $rel = lcfirst(substr($method, 3));
            $info = $cls::relationInfo($rel) ?? throw new \BadMethodCallException("$method(): $cls has no relation $rel()");
            $related = $info['related'];
            $f = $related::factory();
            if (is_int($args[0] ?? null)) {
                $f = $f->count(array_shift($args));
            }
            if ($args && (is_array($args[0]) || $args[0] instanceof \Closure)) {
                $f = $f->state($args[0]);
            }
            return $this->has($f, $rel);
        }
        throw new \BadMethodCallException('undefined method ' . static::class . "::$method()");
    }

    // ---- building ----

    /** unsaved model(s): one model, or a list when count() was given */
    public function make(array $attributes = []): Model|array
    {
        if ($this->count === null) {
            return $this->makeInstance($attributes)[0];
        }
        $out = [];
        for ($i = 0; $i < $this->count; $i++) {
            $out[] = $this->makeInstance($attributes)[0];
        }
        return $out;
    }

    /** saved model(s) with their has() children and hasAttached() links: one model, or a list when count() was given */
    public function create(array $attributes = []): Model|array
    {
        if ($this->count === null) {
            return $this->store(...$this->makeInstance($attributes));
        }
        $out = [];
        for ($i = 0; $i < $this->count; $i++) {
            $out[] = $this->store(...$this->makeInstance($attributes));
        }
        return $out;
    }

    /** exactly one unsaved model (count() ignored) */
    public function makeOne(array $attributes = []): Model
    {
        return $this->count(null)->makeInstance($attributes)[0];
    }

    /** exactly one saved model (count() ignored) */
    public function createOne(array $attributes = []): Model
    {
        return $this->count(null)->create($attributes);
    }

    /** createMany(3) or createMany([['title' => 'a'], ['title' => 'b']]) — always a list */
    public function createMany(int|array $records = 1): array
    {
        if (is_int($records)) {
            return $this->count($records)->create();
        }
        $f = $this->count(null);
        $out = [];
        foreach ($records as $attrs) {
            $out[] = $f->create($attrs);
        }
        return $out;
    }

    /** the attributes only (array, or a list of arrays with count()); belongsTo factories in them are created */
    public function raw(array $attributes = []): array
    {
        if ($this->count === null) {
            return $this->attributes($attributes);
        }
        $out = [];
        for ($i = 0; $i < $this->count; $i++) {
            $out[] = $this->attributes($attributes);
        }
        return $out;
    }

    /** @return array{0: Model, 1: array} the model and the attributes it was made with */
    private function makeInstance(array $attributes): array
    {
        $cls = $this->modelName();
        $a = $this->attributes($attributes);
        $m = new $cls();
        $m->forceFill($a);
        foreach ($this->afterMaking as $cb) {
            $cb($m);
        }
        return [$m, $a];
    }

    /**
     * inserts the model: the factory's attributes and the columns callbacks changed (the others keep their database defaults),
     * then has() children, hasAttached() links and afterCreating() callbacks
     */
    private function store(Model $m, array $attrs): Model
    {
        $cls = get_class($m);
        $blank = new $cls();
        $row = [];
        foreach ($m->attributes() as $k => $v) {
            if ($k !== 'id' && (array_key_exists($k, $attrs) || $v !== $blank->$k)) {
                $row[$k] = $v;
            }
        }
        $m->forceFill($cls::createWith($row, [])->attributes());
        foreach ($this->has as [$factory, $rel]) {
            $q = $m->relationQuery($rel) ?? throw new \RuntimeException('has(): ' . $cls . "::$rel() is not a hasMany / hasOne / morphMany / belongsToMany relation");
            if ($q->pivotRelation() !== null) {
                $q->attach($factory->create());
            } else {
                $factory->state($q->getDefaults())->create();
            }
        }
        foreach ($this->attached as [$related, $pivot, $rel]) {
            $q = $m->relationQuery($rel);
            if ($q === null || $q->pivotRelation() === null) {
                throw new \RuntimeException('hasAttached(): ' . $cls . "::$rel() is not a many-to-many relation");
            }
            $models = $related instanceof Factory ? $related->create() : $related;
            foreach ($models instanceof Model ? [$models] : $models as $r) {
                $q->attach($r, $pivot instanceof \Closure ? $pivot($m) : $pivot);
            }
        }
        foreach ($this->afterCreating as $cb) {
            $cb($m);
        }
        return $m;
    }

    /** definition() + for() parents + states + $attributes, then Factory / Model / Closure values resolved in order */
    private function attributes(array $attributes): array
    {
        $a = $this->definition();
        $cls = $this->modelName();
        foreach ($this->for as [$parent, $rel]) {
            $info = $cls::relationInfo($rel) ?? throw new \RuntimeException("for(): $cls has no relation $rel()");
            if ($info['kind'] === 'belongs') {
                $a[$info['foreignKey']] = fn () => $parent->model()->{$info['key']};
            } elseif ($info['kind'] === 'morphTo') {
                $a[$info['type']] = fn () => $parent->model()->getMorphClass();
                $a[$info['foreignKey']] = fn () => $parent->model()->{$info['key']};
            } else {
                throw new \RuntimeException("for(): $cls::$rel() is not a belongsTo / morphTo relation");
            }
        }
        foreach ($this->states as $state) {
            $a = array_merge($a, match (true) {
                $state instanceof Sequence => $state->next($a),
                $state instanceof \Closure => $state($a),
                default => $state,
            });
        }
        $a = array_merge($a, $attributes);
        foreach ($a as $k => $v) {
            if ($v instanceof Factory) {
                $made = $v->count(null)->create();
                $a[$k] = $made->id;
            } elseif ($v instanceof Model) {
                $a[$k] = $v->id;
            } elseif ($v instanceof \Closure) {
                $a[$k] = $v($a);
            }
        }
        return $a;
    }

    private static function snake(string $cls): string
    {
        $short = substr((string)strrchr('\\' . $cls, '\\'), 1);
        return strtolower((string)preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $short));
    }

    private static function camel(string $snake): string
    {
        return lcfirst(implode('', array_map('ucfirst', explode('_', $snake))));
    }
}

/** a for() parent: a model, or a factory whose model is created once (on first use) */
final class FactoryParent
{
    private ?Model $made = null;

    public function __construct(private Factory|Model $parent)
    {
    }

    public function model(): Model
    {
        if ($this->parent instanceof Model) {
            return $this->parent;
        }
        return $this->made ??= $this->parent->count(null)->create();
    }
}

/**
 * a state that cycles: new Sequence(['role' => 'admin'], ['role' => 'user'], fn (Sequence $s) => ['name' => "User {$s->index}"])
 * $index counts the models it has been applied to
 */
final class Sequence
{
    public int $index = 0;
    public int $count;
    private array $states;

    public function __construct(array|\Closure ...$states)
    {
        $this->states = $states;
        $this->count = count($states);
    }

    public function next(array $attributes = []): array
    {
        if ($this->count === 0) {
            return [];
        }
        $s = $this->states[$this->index % $this->count];
        $out = $s instanceof \Closure ? $s($this, $attributes) : $s;
        $this->index++;
        return $out;
    }
}

/** database seeder: run() fills tables (phpn db:seed [--class=X], phpn migrate --seed) */
abstract class Seeder
{
    /** @var array<string, \Closure(): Seeder> seeder class -> constructor (the project bootstrap registers database/seeders/*.php) */
    public static array $seeders = [];
    /** print "Seeding: X" lines (phpn db:seed turns it on) */
    public static bool $verbose = false;

    abstract public function run(): void;

    /** runs other seeders: $this->call(UserSeeder::class) or $this->call([A::class, B::class]) */
    public function call(string|array $class, bool $silent = false): static
    {
        foreach (is_array($class) ? $class : [$class] as $c) {
            self::seed($c, $silent);
        }
        return $this;
    }

    public function callSilent(string|array $class): static
    {
        return $this->call($class, true);
    }

    /** runs a seeder by class: Seeder::seed() (DatabaseSeeder), Seeder::seed('UserSeeder'), Seeder::seed(UserSeeder::class) */
    public static function seed(string $class = 'DatabaseSeeder', bool $silent = false): void
    {
        $full = self::resolve($class);
        if (self::$verbose && !$silent) {
            echo "Seeding: $full\n";
        }
        $seeder = isset(self::$seeders[$full]) ? (self::$seeders[$full])() : new $full();
        $seeder->run();
    }

    /** the full class name of a registered seeder (a short name is looked up in Database\Seeders) */
    public static function resolve(string $class): string
    {
        $class = ltrim($class, '\\');
        if (isset(self::$seeders[$class])) {
            return $class;
        }
        if (isset(self::$seeders['Database\\Seeders\\' . $class])) {
            return 'Database\\Seeders\\' . $class;
        }
        if (class_exists($class) && is_subclass_of($class, Seeder::class)) {
            return $class;
        }
        throw new \RuntimeException("seeder not found: $class (database/seeders/$class.php, phpn make:seeder)");
    }
}

/**
 * fake data, deterministic after seed(): fake()->seed(1); fake()->name();
 * names, emails, words / sentences / paragraphs, numbers, booleans, dates (strings, UTC), uuids, colors ...
 */
final class Faker
{
    private static ?Faker $shared = null;
    private int $state = 1;
    private ?FakerUnique $uniqueProxy = null;

    private const FIRST = ['James', 'Mary', 'John', 'Patricia', 'Robert', 'Jennifer', 'Michael', 'Linda', 'William', 'Elizabeth',
        'David', 'Barbara', 'Richard', 'Susan', 'Joseph', 'Jessica', 'Thomas', 'Sarah', 'Charles', 'Karen', 'Daniel', 'Nancy',
        'Matthew', 'Lisa', 'Anthony', 'Betty', 'Mark', 'Sandra', 'Paul', 'Ashley', 'Steven', 'Emily', 'Andrew', 'Donna', 'Kevin', 'Michelle'];
    private const LAST = ['Smith', 'Johnson', 'Williams', 'Brown', 'Jones', 'Garcia', 'Miller', 'Davis', 'Rodriguez', 'Martinez',
        'Hernandez', 'Lopez', 'Gonzalez', 'Wilson', 'Anderson', 'Thomas', 'Taylor', 'Moore', 'Jackson', 'Martin', 'Lee', 'Perez',
        'Thompson', 'White', 'Harris', 'Sanchez', 'Clark', 'Ramirez', 'Lewis', 'Robinson', 'Walker', 'Young', 'Allen', 'King'];
    private const WORDS = ['lorem', 'ipsum', 'dolor', 'sit', 'amet', 'consectetur', 'adipiscing', 'elit', 'sed', 'do', 'eiusmod',
        'tempor', 'incididunt', 'ut', 'labore', 'et', 'dolore', 'magna', 'aliqua', 'enim', 'ad', 'minim', 'veniam', 'quis',
        'nostrud', 'exercitation', 'ullamco', 'laboris', 'nisi', 'aliquip', 'ex', 'ea', 'commodo', 'consequat', 'duis', 'aute',
        'irure', 'in', 'reprehenderit', 'voluptate', 'velit', 'esse', 'cillum', 'fugiat', 'nulla', 'pariatur', 'excepteur', 'sint',
        'occaecat', 'cupidatat', 'non', 'proident', 'sunt', 'culpa', 'qui', 'officia', 'deserunt', 'mollit', 'anim', 'id', 'est', 'laborum'];
    private const CITIES = ['Springfield', 'Riverside', 'Fairview', 'Madison', 'Georgetown', 'Clinton', 'Salem', 'Franklin',
        'Greenville', 'Bristol', 'Oakland', 'Ashland', 'Burlington', 'Manchester', 'Milton', 'Newport', 'Oxford', 'Kingston'];
    private const COUNTRIES = ['Argentina', 'Australia', 'Brazil', 'Canada', 'Chile', 'Denmark', 'Egypt', 'Finland', 'France',
        'Germany', 'India', 'Italy', 'Japan', 'Kenya', 'Mexico', 'Netherlands', 'Norway', 'Peru', 'Poland', 'Portugal', 'Spain',
        'Sweden', 'Turkey', 'Uzbekistan', 'Vietnam'];
    private const STREETS = ['Main', 'Oak', 'Pine', 'Maple', 'Cedar', 'Elm', 'Lake', 'Hill', 'Park', 'Washington', 'Sunset', 'River'];
    private const STREET_SUFFIX = ['Street', 'Avenue', 'Road', 'Lane', 'Drive', 'Court', 'Way', 'Boulevard'];
    private const COMPANY_SUFFIX = ['Inc', 'LLC', 'Group', 'Ltd', 'and Sons', 'PLC'];
    private const JOBS = ['Engineer', 'Designer', 'Manager', 'Accountant', 'Teacher', 'Nurse', 'Developer', 'Analyst', 'Consultant',
        'Architect', 'Writer', 'Chef', 'Pilot', 'Librarian', 'Photographer'];
    private const COLORS = ['red', 'green', 'blue', 'yellow', 'orange', 'purple', 'pink', 'brown', 'black', 'white', 'gray',
        'teal', 'navy', 'olive', 'maroon', 'silver', 'lime', 'aqua'];
    private const TLDS = ['com', 'org', 'net', 'info', 'io'];
    private const SAFE_DOMAINS = ['example.com', 'example.org', 'example.net'];

    public function __construct(?int $seed = null)
    {
        $this->seed($seed);
    }

    /** the shared generator fake() returns */
    public static function instance(): Faker
    {
        return self::$shared ??= new Faker();
    }

    /** the same seed gives the same values (null — a random seed) */
    public function seed(?int $seed = null): void
    {
        $s = $seed ?? random_int(1, 0x7FFFFFFF);
        $s = ($s ^ 0x5DEECE66) & 0xFFFFFFFF;
        $this->state = $s === 0 ? 0x6D2B79F5 : $s;
        for ($i = 0; $i < 4; $i++) {
            $this->next32();
        }
        $this->uniqueProxy?->reset();
    }

    /** xorshift32: the next 32-bit value */
    private function next32(): int
    {
        $x = $this->state;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;
        $this->state = $x & 0xFFFFFFFF;
        return $this->state;
    }

    // ---- numbers ----

    /** an integer in [$min, $max] */
    public function numberBetween(int $min = 0, int $max = 2147483647): int
    {
        if ($min > $max) {
            [$min, $max] = [$max, $min];
        }
        $span = $max - $min + 1;
        $r = $span > 0xFFFFFFFF || $span <= 0 ? (($this->next32() << 31) ^ $this->next32()) : $this->next32();
        return $span <= 0 ? $min + $r : $min + $r % $span;
    }

    /** 0..9 */
    public function randomDigit(): int
    {
        return $this->numberBetween(0, 9);
    }

    /** 1..9 */
    public function randomDigitNotNull(): int
    {
        return $this->numberBetween(1, 9);
    }

    /** a number with up to $nbDigits digits (exactly $nbDigits when $strict) */
    public function randomNumber(int $nbDigits = 6, bool $strict = false): int
    {
        $nbDigits = max(1, min(18, $nbDigits));
        $max = (int)str_repeat('9', $nbDigits);
        return $this->numberBetween($strict ? (int)('1' . str_repeat('0', $nbDigits - 1)) : 0, $max);
    }

    /** a float in [$min, $max] with at most $nbMaxDecimals decimals */
    public function randomFloat(int $nbMaxDecimals = 2, float $min = 0, float $max = 100): float
    {
        $r = $this->next32() / 4294967295;
        return round($min + $r * ($max - $min), $nbMaxDecimals);
    }

    /** true with $chanceOfGettingTrue percent */
    public function boolean(int $chanceOfGettingTrue = 50): bool
    {
        return $this->numberBetween(1, 100) <= $chanceOfGettingTrue;
    }

    // ---- choices ----

    public function randomElement(array $items): mixed
    {
        if (!$items) {
            return null;
        }
        $values = array_values($items);
        return $values[$this->numberBetween(0, count($values) - 1)];
    }

    /** $count different elements (in the array's order) */
    public function randomElements(array $items, int $count = 1): array
    {
        $keys = array_keys($items);
        $picked = array_slice($this->shuffleArray($keys), 0, max(0, min($count, count($keys))));
        $out = [];
        foreach ($keys as $k) {
            if (in_array($k, $picked, true)) {
                $out[] = $items[$k];
            }
        }
        return $out;
    }

    public function randomKey(array $items): int|string|null
    {
        return $items ? $this->randomElement(array_keys($items)) : null;
    }

    /** the array in random order (keys are not kept) */
    public function shuffleArray(array $items): array
    {
        $items = array_values($items);
        for ($i = count($items) - 1; $i > 0; $i--) {
            $j = $this->numberBetween(0, $i);
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }
        return $items;
    }

    public function shuffleString(string $s): string
    {
        return implode('', $this->shuffleArray(str_split($s)));
    }

    /** '###-??' -> '381-qd': # a digit, ? a letter, * either */
    public function bothify(string $pattern): string
    {
        return $this->fill($pattern, true, true);
    }

    /** '###' -> '381' */
    public function numerify(string $pattern = '###'): string
    {
        return $this->fill($pattern, true, false);
    }

    /** '????' -> 'qdxe' */
    public function lexify(string $pattern = '????'): string
    {
        return $this->fill($pattern, false, true);
    }

    private function fill(string $pattern, bool $digits, bool $letters): string
    {
        $out = '';
        foreach (str_split($pattern) as $ch) {
            if ($ch === '*' && $digits && $letters) {
                $ch = $this->boolean() ? '#' : '?';
            }
            $out .= match (true) {
                $ch === '#' && $digits => (string)$this->randomDigit(),
                $ch === '?' && $letters => chr(97 + $this->numberBetween(0, 25)),
                default => $ch,
            };
        }
        return $out;
    }

    // ---- people and places ----

    public function firstName(): string
    {
        return $this->randomElement(self::FIRST);
    }

    public function lastName(): string
    {
        return $this->randomElement(self::LAST);
    }

    public function name(): string
    {
        return $this->firstName() . ' ' . $this->lastName();
    }

    public function userName(): string
    {
        $first = strtolower($this->firstName());
        return match ($this->numberBetween(0, 2)) {
            0 => $first . '.' . strtolower($this->lastName()),
            1 => $first . $this->numberBetween(1, 99),
            default => $first . '_' . strtolower($this->lastName()),
        };
    }

    /** an address at example.com / .org / .net (never a real mailbox) */
    public function safeEmail(): string
    {
        return $this->userName() . '@' . $this->randomElement(self::SAFE_DOMAINS);
    }

    public function email(): string
    {
        return $this->safeEmail();
    }

    public function domainWord(): string
    {
        return strtolower($this->lastName());
    }

    public function domainName(): string
    {
        return $this->domainWord() . '.' . $this->randomElement(self::TLDS);
    }

    public function url(): string
    {
        return 'https://www.' . $this->domainName() . '/' . $this->slug(3);
    }

    public function phoneNumber(): string
    {
        return $this->numerify('###-###-####');
    }

    public function city(): string
    {
        return $this->randomElement(self::CITIES);
    }

    public function country(): string
    {
        return $this->randomElement(self::COUNTRIES);
    }

    public function streetAddress(): string
    {
        return $this->numberBetween(1, 9999) . ' ' . $this->randomElement(self::STREETS) . ' ' . $this->randomElement(self::STREET_SUFFIX);
    }

    public function postcode(): string
    {
        return $this->numerify('#####');
    }

    public function address(): string
    {
        return $this->streetAddress() . ', ' . $this->city() . ' ' . $this->postcode();
    }

    public function company(): string
    {
        return $this->lastName() . ' ' . $this->randomElement(self::COMPANY_SUFFIX);
    }

    public function jobTitle(): string
    {
        return $this->randomElement(self::JOBS);
    }

    // ---- text ----

    public function word(): string
    {
        return $this->randomElement(self::WORDS);
    }

    /** a list of words, or a string with $asText */
    public function words(int $nb = 3, bool $asText = false): array|string
    {
        $out = [];
        for ($i = 0; $i < $nb; $i++) {
            $out[] = $this->word();
        }
        return $asText ? implode(' ', $out) : $out;
    }

    /** 'Lorem ipsum dolor sit.' — $nbWords words */
    public function sentence(int $nbWords = 6): string
    {
        return $nbWords <= 0 ? '' : ucfirst((string)$this->words($nbWords, true)) . '.';
    }

    public function sentences(int $nb = 3, bool $asText = false): array|string
    {
        $out = [];
        for ($i = 0; $i < $nb; $i++) {
            $out[] = $this->sentence($this->numberBetween(4, 10));
        }
        return $asText ? implode(' ', $out) : $out;
    }

    public function paragraph(int $nbSentences = 3): string
    {
        return (string)$this->sentences($nbSentences, true);
    }

    public function paragraphs(int $nb = 3, bool $asText = false): array|string
    {
        $out = [];
        for ($i = 0; $i < $nb; $i++) {
            $out[] = $this->paragraph($this->numberBetween(2, 5));
        }
        return $asText ? implode("\n\n", $out) : $out;
    }

    /** text of at most $maxNbChars characters (whole sentences, the last one cut at a word) */
    public function text(int $maxNbChars = 200): string
    {
        $text = '';
        while (true) {
            $s = $this->sentence($this->numberBetween(4, 10));
            $next = $text === '' ? $s : "$text $s";
            if (strlen($next) > $maxNbChars) {
                break;
            }
            $text = $next;
        }
        if ($text === '') {
            $text = rtrim(substr($this->sentence(3), 0, max(1, $maxNbChars - 1)), ' .') . '.';
        }
        return $text;
    }

    /** 'lorem-ipsum-dolor' */
    public function slug(int $nbWords = 6): string
    {
        return implode('-', (array)$this->words(max(1, $nbWords)));
    }

    public function password(int $minLength = 8, int $maxLength = 16): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!#$%&*+-=?@_';
        $out = '';
        for ($i = $this->numberBetween($minLength, $maxLength); $i > 0; $i--) {
            $out .= $chars[$this->numberBetween(0, strlen($chars) - 1)];
        }
        return $out;
    }

    // ---- dates (UTC strings; $max / $start / $end: unix seconds or a strtotime() string) ----

    private static function ts(int|string $t): int
    {
        return is_int($t) ? $t : (int)strtotime($t);
    }

    /** unix seconds in [0, $max] */
    public function unixTime(int|string $max = 'now'): int
    {
        return $this->numberBetween(0, self::ts($max));
    }

    /** 'Y-m-d H:i:s' between 1970 and $max */
    public function dateTime(int|string $max = 'now'): string
    {
        return gmdate('Y-m-d H:i:s', $this->unixTime($max));
    }

    /** 'Y-m-d H:i:s' between $start and $end */
    public function dateTimeBetween(int|string $start = '-30 years', int|string $end = 'now'): string
    {
        return gmdate('Y-m-d H:i:s', $this->numberBetween(self::ts($start), self::ts($end)));
    }

    public function date(string $format = 'Y-m-d', int|string $max = 'now'): string
    {
        return gmdate($format, $this->unixTime($max));
    }

    public function time(string $format = 'H:i:s', int|string $max = 'now'): string
    {
        return gmdate($format, $this->unixTime($max));
    }

    /** ISO 8601: 2003-10-21T16:05:52+00:00 */
    public function iso8601(int|string $max = 'now'): string
    {
        return gmdate('Y-m-d\TH:i:sP', $this->unixTime($max));
    }

    public function year(int|string $max = 'now'): string
    {
        return $this->date('Y', $max);
    }

    // ---- identifiers and colors ----

    /** a version 4 UUID: 1b4e28ba-2fa1-4d3b-a3f5-ef19b3a7c3d2 */
    public function uuid(): string
    {
        $h = sprintf('%08x%08x%08x%08x', $this->next32(), $this->next32(), $this->next32(), $this->next32());
        $variant = dechex(8 + $this->numberBetween(0, 3));
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-' . $variant . substr($h, 17, 3) . '-' . substr($h, 20, 12);
    }

    /** a hex string of $length characters */
    public function sha1Like(int $length = 40): string
    {
        $out = '';
        while (strlen($out) < $length) {
            $out .= sprintf('%08x', $this->next32());
        }
        return substr($out, 0, $length);
    }

    public function hexColor(): string
    {
        return sprintf('#%06x', $this->numberBetween(0, 0xFFFFFF));
    }

    public function colorName(): string
    {
        return $this->randomElement(self::COLORS);
    }

    // ---- modifiers ----

    /** values not returned before by this proxy: fake()->unique()->email(); unique(true) starts over */
    public function unique(bool $reset = false): FakerUnique
    {
        $this->uniqueProxy ??= new FakerUnique($this);
        if ($reset) {
            $this->uniqueProxy->reset();
        }
        return $this->uniqueProxy;
    }

    /** fake()->optional()->word() — the value, or $default with probability 1 - $weight */
    public function optional(float $weight = 0.5, mixed $default = null): FakerOptional
    {
        return new FakerOptional($this, $this->next32() / 4294967295 < $weight, $default);
    }
}

/** fake()->unique(): retries until a value that was not returned before (per method) */
final class FakerUnique
{
    /** @var array<string, array<string, true>> */
    private array $seen = [];

    public function __construct(private Faker $faker)
    {
    }

    public function reset(): void
    {
        $this->seen = [];
    }

    public function __call(string $method, array $args): mixed
    {
        for ($i = 0; $i < 10000; $i++) {
            $v = $this->faker->$method(...$args);
            $key = json_encode($v);
            if (!isset($this->seen[$method][$key])) {
                $this->seen[$method][$key] = true;
                return $v;
            }
        }
        throw new \OverflowException("unique(): no new value for $method() after 10000 tries");
    }
}

/** fake()->optional(): the generated value or the default */
final class FakerOptional
{
    public function __construct(private Faker $faker, private bool $use, private mixed $default)
    {
    }

    public function __call(string $method, array $args): mixed
    {
        return $this->use ? $this->faker->$method(...$args) : $this->default;
    }
}
