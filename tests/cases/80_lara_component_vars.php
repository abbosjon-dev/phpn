<?php
// Blade component data: public properties and public methods of the class, found by reflection
abstract class BaseComp {
    protected static array $methodCache = [];
    protected static array $propertyCache = [];
    public $attributes;
    abstract public function render();
    public function data() {
        return array_merge($this->props(), $this->methods());
    }
    protected function props() {
        $class = get_class($this);
        if (!isset(static::$propertyCache[$class])) {
            $r = new ReflectionClass($this);
            static::$propertyCache[$class] = array_map(fn (ReflectionProperty $p) => $p->getName(), array_values(array_filter(
                $r->getProperties(ReflectionProperty::IS_PUBLIC),
                fn (ReflectionProperty $p) => !$p->isStatic() && !$this->ignore($p->getName())
            )));
        }
        $values = [];
        foreach (static::$propertyCache[$class] as $p) {
            $values[$p] = $this->{$p};
        }
        return $values;
    }
    protected function methods() {
        $class = get_class($this);
        if (!isset(static::$methodCache[$class])) {
            $r = new ReflectionClass($this);
            static::$methodCache[$class] = array_values(array_map(fn (ReflectionMethod $m) => $m->getName(), array_filter(
                $r->getMethods(ReflectionMethod::IS_PUBLIC), fn (ReflectionMethod $m) => !$this->ignore($m->getName()))));
        }
        $values = [];
        foreach (static::$methodCache[$class] as $m) {
            $values[$m] = $this->fromMethod(new ReflectionMethod($this, $m));
        }
        return $values;
    }
    protected function fromMethod(ReflectionMethod $m) {
        return $m->getNumberOfParameters() === 0
            ? (function () use ($m) { $n = $m->getName(); return fn () => $this->{$n}(); })()
            : Closure::fromCallable([$this, $m->getName()]);
    }
    protected function ignore($name) {
        return str_starts_with($name, '__') || in_array($name, ['data', 'render', 'attributes']);
    }
}
class Alert extends BaseComp {
    public static $count = 0;
    protected $hidden = 1;
    public function __construct(public string $type = 'info', public bool $dismissible = false) {}
    public function icon(): string { return $this->type === 'warning' ? '!' : 'i'; }
    public function isLoud(string $level): bool { return $this->type === $level; }
    protected function secret() {}
    public function render() { return 'x'; }
}
$a = new Alert('warning');
$d = $a->data();
echo implode(',', array_keys($d)), "\n";
echo $d['icon'](), ' ', var_export($d['isLoud']('warning'), true), ' ', var_export($d['isLoud']('x'), true), "\n";
$rm = new ReflectionMethod($a, 'isLoud');
echo $rm->getNumberOfParameters(), ' ', $rm->getName(), ' ', $rm->class, "\n";
$names = array_map(fn ($m) => $m->class . '::' . $m->getName(), (new ReflectionClass('Alert'))->getMethods());
sort($names);
echo implode(' ', $names), "\n";
