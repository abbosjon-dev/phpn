<?php
// Arguments of built-in functions checked against the parameter types PHP declares, the deprecated callable forms
// ("self::m", ["parent", "m"], [X, "Y::m"]), #[\Deprecated] traits and other conformance fixes

set_error_handler(function (int $no, string $msg, string $file, int $line): bool {
    echo "  [$no] $msg (line $line)\n";
    return true;
});

function show(string $title, callable $f): void
{
    echo "$title\n";
    try {
        echo '  => ', var_export($f(), true), "\n";
    } catch (Throwable $e) {
        echo '  ', get_class($e), ': ', $e->getMessage(), "\n";
    }
}

$null = null;
$arr = [1, 2];
$obj = new stdClass();
$str = 'abc';
$lead = '12abc';
$flt = 2.5;

show('null to a string parameter', fn () => strlen($null));
show('array to a string parameter', fn () => strtoupper($arr));
show('non-numeric string to an int parameter', fn () => str_repeat('x', $str));
show('leading-numeric string to an int parameter', fn () => str_repeat('x', $lead));
show('fractional float to an int parameter', fn () => str_repeat('x', $flt));
show('object to a string parameter', fn () => trim($obj));
show('string to an array parameter', fn () => array_sum($str));
show('null to an array parameter', fn () => array_keys($null));
show('null to an int|float parameter', fn () => round($null));
show('numeric string to an int parameter', fn () => substr($str, '1'));
show('null to an int parameter', fn () => str_pad($str, $null));
show('implode with null', fn () => implode(',', $null));
show('explode with an empty separator', fn () => explode('', 'a b'));
show('range with an integral float step', fn () => range(1, 3, 1.0));

class Base82
{
    public function foo(): string
    {
        return 'Base82::foo';
    }
}
class Child82 extends Base82
{
    public function foo(): string
    {
        return 'Child82::foo';
    }

    public function run(): void
    {
        foreach (['self::foo', 'parent::foo', ['self', 'foo'], ['parent', 'foo'], ['Child82', 'parent::foo'],
                     [$this, 'Base82::foo']] as $c) {
            show('callable ' . json_encode(is_array($c) && is_object($c[0]) ? ['$this', $c[1]] : $c), fn () => call_user_func($c));
        }
        echo "  is_callable: ";
        var_dump(is_callable('self::foo'));
    }
}
(new Child82())->run();

#[\Deprecated('use another one')]
trait OldTrait82
{
    public function hello(): string
    {
        return 'hello';
    }
}
echo "class using a deprecated trait\n";
class UsesOld82
{
    use OldTrait82;
}
echo '  ', (new UsesOld82())->hello(), "\n";

trait AbstractT82
{
    abstract public function t(): string;
}
class ImplementsT82
{
    use AbstractT82;

    #[\Override]
    public function t(): string
    {
        return 'implements the trait method';
    }
}
echo '  ', (new ImplementsT82())->t(), "\n";

function finallyReturn(): int
{
    try {
        return 1;
    } finally {
        $x = 2;
    }
}
echo 'finally: ', finallyReturn(), "\n";
