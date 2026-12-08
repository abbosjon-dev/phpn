<?php

// Named arguments are mapped by the signature of the method actually called — also when unrelated classes have
// methods of the same name with different parameters (compile-time binding when the receiver class is known,
// run-time mapping otherwise).

class Invoice
{
    public function create(int $amount, string $currency = 'USD', string $note = ''): string
    {
        return "invoice $amount $currency" . ($note !== '' ? " ($note)" : '');
    }

    public static function make(string $currency, int $amount = 0): string
    {
        return "make invoice $amount $currency";
    }

    public function validate(array $data, bool $strict = false): string
    {
        return 'invoice validate ' . count($data) . ($strict ? ' strict' : '');
    }
}

class User
{
    public function create(string $name, int $age = 0, string $role = 'user'): string
    {
        return "user $name $age $role";
    }

    public static function make(int $amount, string $currency = 'EUR'): string
    {
        return "make user $amount $currency";
    }

    public function validate(bool $strict, array $rules = []): string
    {
        return 'user validate ' . ($strict ? 'strict ' : '') . implode(',', $rules);
    }
}

// override with renamed parameters: PHP uses the names of the called method
class Base
{
    public function greet(string $name, string $greeting = 'Hello'): string
    {
        return "$greeting, $name";
    }

    public static function build(string $title, int $size = 1): string
    {
        return static::class . " build $title $size";
    }

    public function callStatic(): string
    {
        return static::build(size: 3, title: 'via static');
    }

    public function selfGreet(): string
    {
        return $this->greet(greeting: 'Hi', name: 'self');
    }
}

class Child extends Base
{
    public function greet(string $who, string $greeting = 'Hey'): string
    {
        return "$greeting there, $who";
    }

    public static function build(string $label, int $size = 2): string
    {
        return "Child build $label $size";
    }
}

class Variadic
{
    public function create(string $first, ...$rest): string
    {
        return $first . ' ' . json_encode($rest);
    }
}

class Magic
{
    public function __call(string $name, array $args): string
    {
        return "$name " . json_encode($args);
    }

    public static function __callStatic(string $name, array $args): string
    {
        return "static $name " . json_encode($args);
    }
}

// typed receivers (compile-time binding)
function invoice(Invoice $i): string
{
    return $i->create(currency: 'UZS', amount: 5);
}

function user(User $u): string
{
    return $u->create(role: 'admin', name: 'Ann');
}

// untyped receiver (run-time mapping)
function untyped($obj, string $what): string
{
    return match ($what) {
        'invoice' => $obj->create(amount: 7, note: 'n'),
        'user' => $obj->create(name: 'Bob', age: 30),
        'variadic' => $obj->create(first: 'v', extra: 1, more: 2),
        'magic' => $obj->create(amount: 1, name: 'm'),
    };
}

echo invoice(new Invoice()), "\n";
echo user(new User()), "\n";
echo (new Invoice())->create(note: 'direct', amount: 1), "\n";
echo (new User())->create(age: 5, name: 'Direct'), "\n";
echo untyped(new Invoice(), 'invoice'), "\n";
echo untyped(new User(), 'user'), "\n";
echo untyped(new Variadic(), 'variadic'), "\n";
echo untyped(new Magic(), 'magic'), "\n";

$objs = [new Invoice(), new User()];
foreach ($objs as $o) {
    // same call, two different signatures
    try {
        echo $o->validate(strict: true), "\n";
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
foreach ([new Invoice(), new User()] as $o) {
    if ($o instanceof Invoice) {
        echo $o->validate(data: [1, 2], strict: true), "\n";
    } else {
        echo $o->validate(rules: ['a', 'b'], strict: false), "\n";
    }
}

// static calls
echo Invoice::make(amount: 3, currency: 'GBP'), "\n";
echo User::make(currency: 'JPY', amount: 4), "\n";
$cls = 'User';
echo $cls::make(amount: 9), "\n";
$cls = 'Invoice';
echo $cls::make(currency: 'CHF'), "\n";
echo Magic::anything(a: 1, b: 2), "\n";

// inheritance: names of the actual method
$people = [new Base(), new Child()];
foreach ($people as $p) {
    try {
        echo $p->greet(name: 'Ann'), "\n";
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
    try {
        echo $p->greet(who: 'Ann'), "\n";
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
    try {
        echo $p->greet('positional', greeting: 'Yo'), "\n";
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
function typedBase(Base $b): string
{
    try {
        return $b->greet(name: 'typed');
    } catch (Error $e) {
        return get_class($e) . ': ' . $e->getMessage();
    }
}
echo typedBase(new Base()), "\n";
echo typedBase(new Child()), "\n";
echo (new Base())->callStatic(), "\n";
try {
    echo (new Child())->callStatic(), "\n";
} catch (Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
echo (new Base())->selfGreet(), "\n";
try {
    echo (new Child())->selfGreet(), "\n";
} catch (Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}

// errors at run time
foreach ([new Invoice(), new User()] as $o) {
    try {
        echo $o->create(currency: 'X'), "\n";
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
    try {
        echo $o->create(1, amount: 2), "\n";
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}

// nullsafe
$maybe = null;
var_dump($maybe?->create(name: 'x'));
$maybe = rand(0, 1) >= 0 ? new User() : new Invoice(); // random-ok: always true
echo $maybe?->create(name: 'nullsafe'), "\n";

// argument evaluation order is left to right
function trace(string $s): string
{
    echo "[$s]";
    return $s;
}
foreach ([new User()] as $o) {
    echo $o->create(role: trace('r'), name: trace('n')), "\n";
}
