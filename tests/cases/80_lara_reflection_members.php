<?php
// ReflectionClass::getProperties() / getMethods() with filters, as Blade class components use them
// (Illuminate\View\Component::extractPublicProperties() / extractPublicMethods())

abstract class Component
{
    public static int $count = 0;
    public $componentName;
    protected $attributes;
    private $secret = 'x';

    abstract public function render();

    public function data(): array
    {
        $out = [];
        foreach ((new ReflectionClass($this))->getProperties(ReflectionProperty::IS_PUBLIC) as $p) {
            if (!$p->isStatic() && $p->getName() !== 'componentName') {
                $out[$p->getName()] = $this->{$p->getName()};
            }
        }
        foreach ((new ReflectionClass($this))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            if (!in_array($m->getName(), ['data', 'render', 'withName', '__construct'], true) && !$m->isStatic()) {
                $out[$m->getName()] = $m->getNumberOfParameters() === 0 ? $this->{$m->getName()}() : Closure::fromCallable([$this, $m->getName()]);
            }
        }
        return $out;
    }

    public function withName(string $n): static
    {
        $this->componentName = $n;
        return $this;
    }

    public static function make(): static
    {
        return new static();
    }
}

class Alert extends Component
{
    public string $type = 'info';
    public bool $dismissible = false;
    protected string $hidden = 'h';
    private int $priv = 1;

    public function __construct(public ?string $title = null)
    {
    }

    public function render()
    {
        return 'alert';
    }

    public function icon(): string
    {
        return $this->type === 'info' ? 'i' : '!';
    }

    public function isLevel(string $level): bool
    {
        return $this->type === $level;
    }

    protected function helper(): void
    {
    }

    private function inner(): void
    {
    }
}

$names = fn (array $list) => implode(', ', array_map(fn ($r) => $r->getName(), $list));
$rc = new ReflectionClass(Alert::class);
$props = $rc->getProperties();
sort($props);
echo "all props: ", $names($props) === '' ? '-' : count($props), "\n";
$pub = array_map(fn ($p) => $p->getName(), $rc->getProperties(ReflectionProperty::IS_PUBLIC));
sort($pub);
echo "public props: ", implode(', ', $pub), "\n";
$prot = array_map(fn ($p) => $p->getName(), $rc->getProperties(ReflectionProperty::IS_PROTECTED));
sort($prot);
echo "protected props: ", implode(', ', $prot), "\n";
$static = array_map(fn ($p) => $p->getName(), $rc->getProperties(ReflectionProperty::IS_STATIC));
echo "static props: ", implode(', ', $static), "\n";
foreach ($rc->getProperties(ReflectionProperty::IS_PRIVATE) as $p) {
    echo "private: ", $p->getName(), ' declared in ', $p->getDeclaringClass()->getName(), "\n";
}
$pm = array_map(fn ($m) => $m->getName(), $rc->getMethods(ReflectionMethod::IS_PUBLIC));
sort($pm);
echo "public methods: ", implode(', ', $pm), "\n";
$sm = array_map(fn ($m) => $m->getName(), $rc->getMethods(ReflectionMethod::IS_STATIC));
echo "static methods: ", implode(', ', $sm), "\n";
$all = array_map(fn ($m) => $m->getName(), $rc->getMethods());
sort($all);
echo "all methods: ", implode(', ', $all), "\n";
foreach ($rc->getMethods(ReflectionMethod::IS_PROTECTED | ReflectionMethod::IS_PRIVATE) as $m) {
    echo $m->getName(), ': ', $m->isProtected() ? 'protected' : 'private', "\n";
}

$a = (new Alert('Hello'))->withName('alert');
$data = $a->data();
ksort($data);
foreach ($data as $k => $v) {
    echo "$k = ", $v instanceof Closure ? 'closure(' . ($v('info') ? 'yes' : 'no') . ')' : var_export($v, true), "\n";
}
