{props string $icon, mixed $label = null, ?callable $on_pick = null, $tap = null, $color = null}
{card}
    {text}{report($icon, $label, $on_pick, $tap, $color)}{/text}
{/card}

{script}
function report(mixed ...$vals): string
{
    $out = [];
    foreach ($vals as $v) {
        $out[] = $v instanceof \Closure ? 'closure' : var_export($v, true);
    }
    echo 'probe: ' . implode(', ', $out) . "\n";
    if ($this->on_pick !== null) {
        ($this->on_pick)();
    }
    return 'ok';
}
{/script}
