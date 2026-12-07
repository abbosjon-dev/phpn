<?php

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Support\Arr;

// collections
$c = collect([['name' => 'ann', 'age' => 31, 'team' => 'a'], ['name' => 'bob', 'age' => 25, 'team' => 'b'], ['name' => 'cy', 'age' => 40, 'team' => 'a']]);
echo $c->pluck('name')->implode(', '), "\n";
echo $c->where('age', '>', 30)->count(), ' ', $c->sum('age'), ' ', $c->avg('age'), ' ', $c->max('age'), "\n";
echo json_encode($c->groupBy('team')->map->count()), "\n";
echo json_encode($c->sortByDesc('age')->values()->pluck('name')), "\n";
echo json_encode($c->keyBy('name')->map(fn ($p) => $p['age'] * 2)), "\n";
echo json_encode(collect([1, 2, 3, 4, 5, 6])->chunk(2)->map->sum()), "\n";
echo json_encode(collect([3, 1, 2])->sort()->values()->all()), ' ', collect(['a', 'b'])->contains('b') ? 'yes' : 'no', "\n";
echo json_encode(collect(['x' => 1, 'y' => 2])->flip()->all()), ' ', json_encode(collect([1, [2, [3]]])->flatten()->all()), "\n";
echo json_encode(Collection::times(3, fn ($i) => $i * $i)->all()), ' ', collect([1, 2, 3])->reduce(fn ($a, $b) => $a + $b, 10), "\n";
echo json_encode(collect([1, 2, 3, 4])->partition(fn ($n) => $n % 2)->map->values()), "\n";
echo json_encode(collect(['a' => 1])->merge(['b' => 2])->mapWithKeys(fn ($v, $k) => [strtoupper($k) => $v])), "\n";
echo collect([1, 2, 3])->pipe(fn ($c) => $c->sum()), ' ', collect()->isEmpty() ? 'empty' : '', "\n";
echo json_encode(collect([1, 2, 3, 4, 5])->filter(fn ($n) => $n > 2)->values()), ' ', json_encode(collect([1, 2])->zip([3, 4])), "\n";
echo json_encode(collect(['b' => 2, 'a' => 1])->sortKeys()), ' ', json_encode(collect([1, 1, 2])->unique()->values()), "\n";
echo collect([1, 2, 3])->first(fn ($n) => $n > 1), ' ', collect([1, 2, 3])->last(), ' ', json_encode(collect([5, 6])->search(6)), "\n";
$lazy = \Illuminate\Support\LazyCollection::make(function () { for ($i = 1; $i <= 1000; $i++) { yield $i; } });
echo json_encode($lazy->filter(fn ($n) => $n % 100 === 0)->take(3)->values()->all()), "\n";

// Str / Arr
echo Str::slug('Hello World From phpn'), ' ', Str::camel('foo_bar_baz'), ' ', Str::snake('FooBarBaz'), ' ', Str::studly('foo-bar'), "\n";
echo Str::plural('child'), ' ', Str::singular('mice'), ' ', Str::limit('The quick brown fox', 9), ' ', Str::random(8) !== '' ? 'rnd' : '', "\n";
echo Str::of('  hello world  ')->trim()->title()->replace('World', 'There')->append('!'), "\n";
echo Str::contains('haystack', 'st') ? 'y' : 'n', Str::startsWith('laravel', 'lar') ? 'y' : 'n', ' ', Str::between('[a]', '[', ']'), ' ', Str::kebab('fooBar'), "\n";
echo Str::length('héllo'), ' ', Str::upper('abc'), ' ', Str::mask('secret', '*', 2), "\n";
$arr = ['user' => ['name' => 'ann', 'roles' => ['admin', 'dev']]];
echo Arr::get($arr, 'user.name'), ' ', json_encode(Arr::dot($arr)), ' ', json_encode(Arr::only(['a' => 1, 'b' => 2], ['a'])), "\n";
Arr::set($arr, 'user.email', 'a@b.c');
echo json_encode(Arr::pluck([['id' => 1], ['id' => 2]], 'id')), ' ', Arr::has($arr, 'user.email') ? 'has' : 'no', ' ', json_encode(Arr::wrap('x')), "\n";
echo json_encode(data_get($arr, 'user.roles.1')), ' ', value(fn () => 'val'), ' ', json_encode(Arr::flatten([1, [2, [3]]])), "\n";

// Carbon (Illuminate\Support\Carbon)
$d = \Illuminate\Support\Carbon::create(2024, 1, 31, 10, 0, 0, 'UTC');
echo $d->addMonthNoOverflow()->toDateString(), ' ', $d->copy()->startOfWeek()->format('D Y-m-d'), ' ', $d->diffInDays($d->copy()->addDays(10)), "\n";

// container
interface Greeter { public function greet(string $n): string; }
class Hello implements Greeter { public function greet(string $n): string { return "hello $n"; } }
class Service { public function __construct(public Greeter $g, public int $times = 2) {} public function run() { return str_repeat($this->g->greet('x') . ';', $this->times); } }
$app = new \Illuminate\Container\Container();
$app->bind(Greeter::class, Hello::class);
$app->singleton('counter', fn () => new ArrayObject([1, 2]));
echo $app->make(Service::class)->run(), ' ', count($app->make('counter')), ' ', $app->make('counter') === $app->make('counter') ? 'same' : 'diff', "\n";
echo $app->call(fn (Greeter $g, $who = 'w') => $g->greet($who)), "\n";
$app->when(Service::class)->needs('$times')->give(3);
echo $app->make(Service::class)->run(), "\n";

// events
$events = new \Illuminate\Events\Dispatcher($app);
class OrderShipped { public function __construct(public int $id) {} }
$events->listen(OrderShipped::class, function (OrderShipped $e) { echo "shipped {$e->id}\n"; });
$events->listen('user.*', function ($name, $payload) { echo "wildcard $name ", json_encode($payload), "\n"; });
$events->dispatch(new OrderShipped(7));
$events->dispatch('user.login', ['ann']);
echo json_encode($events->hasListeners(OrderShipped::class)), "\n";
