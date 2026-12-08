<?php
// class_uses() / ReflectionClass::getTraitNames() (Eloquent boots its models' traits with class_uses_recursive()),
// and $obj['a']['b'] = v through nested ArrayAccess objects (Capsule: $container['config']['database.default'] = ...)

trait HasTimestamps
{
    public function touchIt(): string
    {
        return 'touched';
    }
}

trait SoftDeletes
{
    use HasTimestamps;

    public static function bootSoftDeletes(): void
    {
        echo "booting soft deletes for ", static::class, "\n";
    }
}

trait HasUuid
{
}

class Model
{
    use HasTimestamps;

    public static function bootTraits(): void
    {
        foreach (class_uses_recursive(static::class) as $trait) {
            $m = 'boot' . $trait;
            if (method_exists(static::class, $m)) {
                forward_static_call([static::class, $m]);
            }
        }
    }
}

class Post extends Model
{
    use SoftDeletes, HasUuid;
}

function trait_uses_recursive($trait): array
{
    $traits = class_uses($trait) ?: [];
    foreach ($traits as $t) {
        $traits += trait_uses_recursive($t);
    }
    return $traits;
}

function class_uses_recursive($class): array
{
    $results = [];
    foreach (array_reverse(class_parents($class) ?: []) + [$class => $class] as $c) {
        $results += trait_uses_recursive($c);
    }
    return array_unique($results);
}

var_dump(class_uses(new Post()));
var_dump(class_uses('Model'));
var_dump(class_uses('SoftDeletes'));
var_dump(class_uses('HasUuid'));
print_r(class_uses_recursive(Post::class));
print_r((new ReflectionClass(Post::class))->getTraitNames());
print_r(array_keys((new ReflectionClass(SoftDeletes::class))->getTraits()));
Post::bootTraits();
echo (new Post())->touchIt(), "\n";

class Repo implements ArrayAccess
{
    private array $items = [];

    public function offsetExists(mixed $k): bool
    {
        return isset($this->items[$k]);
    }

    public function offsetGet(mixed $k): mixed
    {
        echo "get $k\n";
        return $this->items[$k] ?? null;
    }

    public function offsetSet(mixed $k, mixed $v): void
    {
        echo "set ", $k ?? '(append)', "\n";
        if ($k === null) {
            $this->items[] = $v;
        } else {
            $this->items[$k] = $v;
        }
    }

    public function offsetUnset(mixed $k): void
    {
        unset($this->items[$k]);
    }
}

$app = new Repo();
$app['config'] = new Repo();
$app['config']['database.default'] = 'sqlite';
$app['config']['list'] = new Repo();
$app['config']['list'][] = 'first';
echo $app['config']['database.default'], "\n";
var_dump(isset($app['config']['list']), isset($app['config']['nope']));

class Holder
{
    public array|Repo $container;
}
$h = new Holder();
$h->container = $app;
$h->container['config']['fetch'] = 5;
echo $app['config']['fetch'], "\n";
