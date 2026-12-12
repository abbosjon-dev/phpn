<?php
// ReflectionClass::getProperties() in declaration order, static properties, getDefaultProperties(),
// ReflectionProperty::isInitialized()

class P
{
    public $pa = 1;
    public static $ps = 2;
    private $ppriv = 3;
    private static $pspriv = 'p';
    protected $pb;
    public int $pt;
}

class C extends P
{
    public static $cs = 'x';
    public $ca;
    public $pa = 9;
    protected static $cs2 = [];
    public int $ci;
    public ?int $cn = null;
    public readonly int $ro;
    public static ?C $inst = null;
}

function names(array $props): string
{
    return implode(', ', array_map(fn ($p) => $p->class . '::' . $p->name . ($p->isStatic() ? ' (static)' : ''), $props));
}

$rc = new ReflectionClass('C');
echo names($rc->getProperties()), "\n";
echo names($rc->getProperties(ReflectionProperty::IS_STATIC)), "\n";
echo names($rc->getProperties(ReflectionProperty::IS_PUBLIC)), "\n";
echo names((new ReflectionClass('P'))->getProperties()), "\n";
echo names((new ReflectionObject(new C()))->getProperties()), "\n";

C::$cs = 'changed';
var_dump($rc->getStaticProperties());
var_dump((new ReflectionClass('P'))->getStaticProperties());
var_dump($rc->getDefaultProperties());
var_dump((new ReflectionClass('P'))->getDefaultProperties());

// getStaticPropertyValue() / setStaticPropertyValue()
var_dump($rc->getStaticPropertyValue('cs'));
var_dump($rc->getStaticPropertyValue('cs2'));
var_dump($rc->getStaticPropertyValue('nope', 'default'));
var_dump($rc->getStaticPropertyValue('pspriv', 'private in the parent'));
foreach (['nope', 'ca'] as $n) {
    try {
        $rc->getStaticPropertyValue($n);
    } catch (ReflectionException $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
    try {
        $rc->setStaticPropertyValue($n, 1);
    } catch (ReflectionException $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
$rc->setStaticPropertyValue('cs', 'new');
var_dump(C::$cs);
$rc->setStaticPropertyValue('cs2', [1, 2]);
var_dump($rc->getStaticPropertyValue('cs2'));
$rc->setStaticPropertyValue('ps', 'through the child');
var_dump(P::$ps);
$c = new C();
$rc->setStaticPropertyValue('inst', $c);
var_dump(C::$inst === $c);

class T
{
    public static int $u;
    public static int $i = 1;
}
$rt = new ReflectionClass('T');
var_dump($rt->getStaticProperties());
var_dump($rt->getDefaultProperties());
try {
    var_dump($rt->getStaticPropertyValue('u'));
} catch (Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
try {
    $rt->setStaticPropertyValue('u', 'abc');
} catch (TypeError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
$rt->setStaticPropertyValue('u', '12');
var_dump(T::$u);
var_dump($rt->getStaticProperties());

// ReflectionProperty::isInitialized()
$o = new C();
$ci = new ReflectionProperty('C', 'ci');
var_dump($ci->isInitialized($o));
$o->ci = 1;
var_dump($ci->isInitialized($o));
$ca = new ReflectionProperty('C', 'ca');
var_dump($ca->isInitialized($o));
unset($o->ca);
var_dump($ca->isInitialized($o));
var_dump((new ReflectionProperty('C', 'cs'))->isInitialized());
var_dump((new ReflectionProperty('T', 'u'))->isInitialized());
var_dump((new ReflectionProperty('C', 'ro'))->isInitialized($o));
var_dump((new ReflectionProperty('P', 'ppriv'))->isInitialized($o));
var_dump((new ReflectionProperty('C', 'pb'))->isInitialized($o));
$o->dyn = 1;
var_dump((new ReflectionProperty($o, 'dyn'))->isInitialized($o));
try {
    var_dump($ci->isInitialized());
} catch (TypeError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
try {
    var_dump($ci->isInitialized(new stdClass()));
} catch (ReflectionException $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
var_dump($ci->isInitialized(new class extends C {}));

// types, readonly and default values of properties
class D
{
    public ?int $a = 1;
    public $b;
    public readonly string $c;
    public static array $s = [1];
}
foreach (['a', 'b', 'c', 's'] as $n) {
    $p = new ReflectionProperty('D', $n);
    var_dump($p->hasType(), (string)$p->getType(), $p->isReadOnly(), $p->isDefault(), $p->hasDefaultValue(), $p->getDefaultValue());
}

// ReflectionObject: the object's dynamic properties
#[AllowDynamicProperties]
class Dyn
{
    public $declared = 1;
}
$o = new Dyn();
$o->extra = 2;
$ro = new ReflectionObject($o);
echo names($ro->getProperties()), "\n";
var_dump($ro->hasProperty('extra'), $ro->getProperty('extra')->isDefault(), $ro->getProperty('declared')->isDefault());
var_dump((new ReflectionClass('Dyn'))->hasProperty('extra'));

class Bug
{
    private static $untyped;
    private static int $typed1;
    private static int $typed2 = 3;
}
$rc = new ReflectionClass(Bug::class);
var_dump($rc->getStaticPropertyValue('untyped'));
try {
    var_dump($rc->getStaticPropertyValue('typed1'));
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
var_dump($rc->getStaticPropertyValue('typed1', 1));
var_dump($rc->getStaticPropertyValue('typed2'));
