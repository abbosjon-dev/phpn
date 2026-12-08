<?php
// phpn-test: native-only (the destructor check scans the C stack conservatively)
// __destruct of an object whose last reference was a dropped call result runs right away (Laravel: the message of
// $fail('...') in closure validation rules, Route::resource(...) registrations)

class Registry
{
    public static array $items = [];
}

class Pending
{
    public static bool $quiet = false;
    private array $opts = [];

    public function __construct(private string $name)
    {
    }

    public function only(string ...$o): static
    {
        $this->opts = $o;
        return $this;
    }

    public function __destruct()
    {
        Registry::$items[] = $this->name . ($this->opts ? '[' . implode(',', $this->opts) . ']' : '');
        if (!self::$quiet) {
            echo "registered {$this->name}\n";
        }
    }
}

function resource(string $name): Pending
{
    return new Pending($name);
}

resource('users');
echo "after users: ", implode(' ', Registry::$items), "\n";
resource('posts')->only('index', 'show');
echo "after posts: ", implode(' ', Registry::$items), "\n";

// kept in a variable: destructed when the script ends
$kept = resource('kept');
$kept->only('a');
echo "kept still pending: ", count(Registry::$items), "\n";

// a closure handing out the object (validation's $fail)
$messages = [];
$fail = function (string $m) use (&$messages) {
    return new class ($m, $messages) {
        public function __construct(private string $m, private array &$sink)
        {
        }

        public function __destruct()
        {
            echo "message: {$this->m}\n";
        }
    };
};
$rule = function ($value, Closure $fail) {
    if ($value > 10) {
        $fail("too big: $value");
    }
    echo "rule done for $value\n";
};
$rule(5, $fail);
$rule(50, $fail);

// stored elsewhere before the result is dropped: not destructed
$store = [];
function remember(array &$store, string $n): Pending
{
    return $store[] = new Pending($n);
}
remember($store, 'stored');
echo "stored count: ", count($store), "\n";

// a plain `new` statement
new Pending('temp');
echo "after temp\n";

// in a loop
for ($i = 0; $i < 3; $i++) {
    resource("loop$i");
}
echo implode(' ', Registry::$items), "\n";
echo "end\n";
Pending::$quiet = true; // the order of the destructors at exit is not the point here
