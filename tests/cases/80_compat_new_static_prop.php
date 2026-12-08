<?php
// `new static::$builder($query)` (Eloquent's Model::newEloquentBuilder()): the class name comes from a static property

class Builder
{
    public function __construct(public string $query)
    {
    }
}

class CustomBuilder extends Builder
{
}

class Model
{
    protected static string $builder = Builder::class;
    public static array $map = ['custom' => CustomBuilder::class];
    public string $cls = Builder::class;

    public function newBuilder(string $q): Builder
    {
        return new static::$builder($q);
    }

    public function fromMap(string $k): Builder
    {
        return new self::$map[$k]("map $k");
    }

    public function fromProp(): Builder
    {
        return new $this->cls('prop');
    }
}

class Post extends Model
{
    protected static string $builder = CustomBuilder::class;
}

foreach ([new Model(), new Post()] as $m) {
    $b = $m->newBuilder('select *');
    echo get_class($m), ': ', get_class($b), ' ', $b->query, "\n";
}
$b = (new Model())->fromMap('custom');
echo get_class($b), ' ', $b->query, "\n";
$b = (new Post())->fromProp();
echo get_class($b), ' ', $b->query, "\n";
$x = new Post();
$b = new $x::$map['custom']('via object');
echo get_class($b), ' ', $b->query, "\n";
$b = new Model::$map['custom']('via name');
echo get_class($b), ' ', $b->query, "\n";
